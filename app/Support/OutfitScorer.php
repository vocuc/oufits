<?php

namespace App\Support;

use App\Models\Hashtag;
use App\Models\Outfit;
use App\Models\StylingRule;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Điểm outfit theo loại giày tính sẵn (a90-fe note/diem-outfit-theo-giay.txt, 2026-12-12): điểm món = tổng trọng số luật
 * phối đồ (styling_rules) của loại giày khớp hashtag outfit. Chuyển nguyên từ worker phối đồ
 * (D:\FlowKit\tao-anh\phoi-do\v2\outfits.py rule_table / item_score) — sửa cách tính thì tăng VERSION.
 *
 * Khoá giày: "<tag>" hoặc "<tag>@got" (sản phẩm có gót vừa / cao mà loại giày ngoài nhóm cao gót: nhận thêm luật "tránh"
 * của cao gót). Mỗi outfit x khoá: dòng context '' = điểm chung (không ghi khi 0), dòng nhãn (dilam, sexy...) chỉ ghi
 * khi khác điểm chung. Điểm của 1 khoá được tính lại khi bộ luật đổi (rules_hash), outfit tính lại khi sửa hashtag.
 */
class OutfitScorer
{
    /** Tăng khi đổi cách tính: mọi điểm cũ tự tính lại. */
    public const VERSION = '1';

    public const WEIGHT = ['best' => 2, 'good' => 1, 'avoid' => -3];

    /** Luật "tránh" ĐÃ DUYỆT: cấm hẳn (outfit có món này bị loại). */
    public const FORBIDDEN = -100;

    /** Điểm <= mức này = có món bị cấm (như worker: FORBIDDEN // 2). */
    public const FORBIDDEN_AT = -50;

    public const HEEL_GROUP = 'giaycaogot';

    private const SKIP_SOURCES = ['ootd_stats'];

    private const SKIP_DIMS = ['other', 'pose', 'age'];

    private ?Collection $rules = null;

    public function __construct(private User $user) {}

    /**
     * @return array{key: string, shoe: array, heel: bool, exact: string[], ootd_shoes: string[]}
     *
     * @throws ValidationException loại giày không có trên A51
     */
    public static function shoe(string $tag, bool $heel = false): array
    {
        $tag = Hashtag::normalize($tag);
        $shoe = ShoeTypes::find($tag);
        if (! $shoe) {
            throw ValidationException::withMessages(['shoe' => "Loại giày {$tag} không có trong danh sách loại giày A51."]);
        }
        $heel = $heel && $shoe['nhom'] !== self::HEEL_GROUP;
        $exact = array_values(array_unique(array_filter(array_map(fn ($t) => Hashtag::normalize($t), [$shoe['tag'], ...$shoe['cung_nghia']]))));

        return [
            'key' => $shoe['tag'].($heel ? '@got' : ''),
            'shoe' => $shoe,
            'heel' => $heel,
            'exact' => $exact,
            // Loại giày gửi bộ lọc luật cấm phối (Outfit::withoutStylingConflicts), như worker ootd_shoes()
            'ootd_shoes' => array_values(array_unique([...$exact, ...($heel ? [self::HEEL_GROUP] : [])])),
        ];
    }

    /** Đảm bảo điểm của khoá giày đúng với bộ luật hiện tại (tính lại nếu cũ). */
    public function ensureFresh(array $shoe): void
    {
        $hash = $this->hash($shoe);
        if ($this->versionHash($shoe['key']) === $hash) {
            return;
        }
        Cache::lock("outfit-scores:{$this->user->id}:{$shoe['key']}", 300)->block(120, function () use ($shoe, $hash) {
            if ($this->versionHash($shoe['key']) !== $hash) {
                $this->rebuild($shoe, $hash);
            }
        });
    }

    /** Tính lại toàn bộ outfit của tài khoản cho 1 khoá giày. */
    public function rebuild(array $shoe, ?string $hash = null): int
    {
        $hash ??= $this->hash($shoe);
        $tables = $this->tables($shoe);
        $tags = DB::table('hashtag_outfit')
            ->join('hashtags', 'hashtags.id', '=', 'hashtag_outfit.hashtag_id')
            ->join('outfits', 'outfits.id', '=', 'hashtag_outfit.outfit_id')
            ->where('outfits.user_id', $this->user->id)
            ->get(['hashtag_outfit.outfit_id', 'hashtags.name'])
            ->groupBy('outfit_id')->map(fn ($rows) => $rows->pluck('name')->all());

        $rows = [];
        foreach ($tags as $outfitId => $names) {
            array_push($rows, ...$this->rows((int) $outfitId, $names, $shoe['key'], $tables));
        }

        DB::transaction(function () use ($shoe, $hash, $rows) {
            DB::table('outfit_shoe_scores')->where('shoe_key', $shoe['key'])
                ->whereIn('outfit_id', DB::table('outfits')->select('id')->where('user_id', $this->user->id))->delete();
            foreach (array_chunk($rows, 1000) as $chunk) {
                DB::table('outfit_shoe_scores')->insert($chunk);
            }
            DB::table('outfit_score_versions')->updateOrInsert(
                ['user_id' => $this->user->id, 'shoe_key' => $shoe['key']],
                ['rules_hash' => $hash, 'built_at' => now()],
            );
        });

        return count($rows);
    }

    /** Outfit vừa tạo / sửa hashtag: tính lại outfit đó cho mọi khoá giày đã tính của chủ outfit (khoá cũ tự tính lại sau). */
    public static function rescoreOutfit(Outfit $outfit): void
    {
        $owner = $outfit->user()->first();
        if (! $owner) {
            return;
        }
        $scorer = new self($owner);
        $names = $outfit->hashtags()->pluck('name')->all();
        foreach (DB::table('outfit_score_versions')->where('user_id', $owner->id)->get() as $version) {
            [$tag, $heel] = array_pad(explode('@', $version->shoe_key, 2), 2, null);
            try {
                $shoe = self::shoe($tag, $heel === 'got');
            } catch (ValidationException) {
                continue;
            }
            if ($scorer->hash($shoe) !== $version->rules_hash) {
                continue;
            }
            $rows = $scorer->rows($outfit->id, $names, $shoe['key'], $scorer->tables($shoe));
            DB::transaction(function () use ($outfit, $shoe, $rows) {
                DB::table('outfit_shoe_scores')->where('shoe_key', $shoe['key'])->where('outfit_id', $outfit->id)->delete();
                DB::table('outfit_shoe_scores')->insert($rows);
            });
        }
    }

    /**
     * Bảng {hashtag: [trọng số, mô tả]} của loại giày cho 1 nhãn (null = không nhãn). GIỐNG worker rule_table: cùng 1 món,
     * luật cụ thể hơn thắng: giày x nhãn > nhóm x nhãn > "tránh" của giày / nhóm > nhãn (mọi giày) > đúng loại > nhóm >
     * chung; cùng mức thì luật user thắng luật claude; cùng mức cùng nguồn thì luật đứng trước (thứ tự như API styling-rules).
     *
     * @return array<string, array{0: int, 1: string}>
     */
    public function table(array $shoe, ?string $context = null): array
    {
        $group = Hashtag::normalize($shoe['shoe']['nhom']);
        $best = [];
        foreach ($this->rules() as $r) {
            if ($r->context !== '' && $r->context !== $context) {
                continue;
            }
            $st = $r->shoe_type;
            $level = in_array($st, $shoe['exact'], true) ? 0 : ($st !== '' && $st === $group ? 1 : ($st === '' ? 2 : null));
            if ($level === null && $shoe['heel'] && $st === self::HEEL_GROUP && $r->relation === 'avoid') {
                $level = 1; // giày có gót nhận luật "tránh" của cao gót như cùng nhóm
            }
            if ($level === null || $r->value === '') {
                continue;
            }
            $key = [self::ruleLevel($level, $r->context !== '', $r->relation), $r->source === 'user' ? 0 : 1];
            if (! isset($best[$r->value]) || $key < $best[$r->value][0]) {
                $where = ($r->raw_shoe ?: 'moi-giay').($r->context !== '' ? '+'.$r->context : '');
                $weight = $r->relation === 'avoid' && $r->is_confirmed ? self::FORBIDDEN : self::WEIGHT[$r->relation];
                $best[$r->value] = [$key, $weight, "{$where}:{$r->relation}"];
            }
        }

        return array_map(fn ($b) => [$b[1], $b[2]], $best);
    }

    /** shoe_level 0 đúng loại / 1 nhóm / 2 mọi giày -> thứ tự ưu tiên (nhỏ thắng). GIỐNG worker rule_level. */
    public static function ruleLevel(int $shoeLevel, bool $hasContext, string $relation): int
    {
        if ($hasContext) {
            return $shoeLevel < 2 ? $shoeLevel : 3;
        }
        if ($relation === 'avoid' && $shoeLevel < 2) {
            return 2;
        }

        return 4 + $shoeLevel;
    }

    /**
     * Điểm món + chi tiết "tag+2" của 1 bộ hashtag.
     *
     * @return array{0: int, 1: string}
     */
    public static function score(array $tags, array $table): array
    {
        $hits = [];
        foreach (array_unique($tags) as $t) {
            if (isset($table[$t])) {
                $hits[] = [$t, $table[$t][0]];
            }
        }
        usort($hits, fn ($a, $b) => $b[1] <=> $a[1] ?: strcmp($a[0], $b[0]));

        return [array_sum(array_column($hits, 1)), implode(', ', array_map(fn ($h) => sprintf('%s%+d', $h[0], $h[1]), $hits))];
    }

    /** Các nhãn có luật (context) của tài khoản. @return string[] */
    public function contexts(): array
    {
        return $this->rules()->pluck('context')->filter()->unique()->sort()->values()->all();
    }

    /** @return array<string, array> ['' => bảng chung, nhãn => bảng nhãn] */
    private function tables(array $shoe): array
    {
        $tables = ['' => $this->table($shoe)];
        foreach ($this->contexts() as $context) {
            $tables[$context] = $this->table($shoe, $context);
        }

        return $tables;
    }

    private function rows(int $outfitId, array $names, string $key, array $tables): array
    {
        [$base, $baseHits] = self::score($names, $tables['']);
        $rows = [];
        if ($base !== 0 || $baseHits !== '') {
            $rows[] = ['outfit_id' => $outfitId, 'shoe_key' => $key, 'context' => '', 'score' => $base, 'hits' => mb_substr($baseHits, 0, 1000)];
        }
        foreach ($tables as $context => $table) {
            if ($context === '') {
                continue;
            }
            [$score, $hits] = self::score($names, $table);
            if ($score !== $base || $hits !== $baseHits) {
                $rows[] = ['outfit_id' => $outfitId, 'shoe_key' => $key, 'context' => $context, 'score' => $score, 'hits' => mb_substr($hits, 0, 1000)];
            }
        }

        return $rows;
    }

    /** Luật dùng để chấm, đã chuẩn hoá, theo thứ tự API styling-rules (shoe_type, dimension, score giảm, id). */
    private function rules(): Collection
    {
        return $this->rules ??= StylingRule::query()->where('user_id', $this->user->id)
            ->whereIn('relation', array_keys(self::WEIGHT))
            ->whereNotIn('source', self::SKIP_SOURCES)
            ->whereNotIn('dimension', self::SKIP_DIMS)
            ->orderBy('shoe_type')->orderBy('dimension')->orderByDesc('score')->orderBy('id')
            ->get(['id', 'shoe_type', 'context', 'dimension', 'value', 'relation', 'source', 'is_confirmed', 'score'])
            ->map(fn (StylingRule $r) => (object) [
                'id' => $r->id,
                'raw_shoe' => (string) $r->shoe_type,
                'shoe_type' => Hashtag::normalize((string) $r->shoe_type),
                'context' => Hashtag::normalize((string) $r->context),
                'value' => Hashtag::normalize((string) $r->value),
                'relation' => $r->relation,
                'source' => $r->source,
                'is_confirmed' => (bool) $r->is_confirmed,
                'score' => $r->score,
            ]);
    }

    private function hash(array $shoe): string
    {
        return hash('sha256', json_encode([self::VERSION, $shoe['shoe'], $shoe['heel'], $this->rules()->map(fn ($r) => array_values((array) $r))->all()]));
    }

    private function versionHash(string $key): ?string
    {
        return DB::table('outfit_score_versions')->where('user_id', $this->user->id)->where('shoe_key', $key)->value('rules_hash');
    }
}
