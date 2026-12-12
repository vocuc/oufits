<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Hashtag;
use App\Models\Outfit;
use App\Support\OutfitScorer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Điểm outfit theo loại giày tính sẵn (a90-fe note/diem-outfit-theo-giay.txt, 2026-12-12). Outfit của chủ token, có ảnh
 * gốc, đã bỏ outfit vi phạm luật cấm phối với loại giày (như GET /api/outfits?rules=1&shoe=).
 *
 *   GET /api/outfit-scores/ranked   worker phối đồ: outfit xếp sẵn cho 1 ảnh (gu xếp hạng, dịp chỉ chặn)
 *   GET /api/outfit-scores/summary  lệnh lập kế hoạch: số outfit phối được theo từng nhãn
 */
class OutfitScoreApiController extends Controller
{
    public const MAX_LIMIT = 200;

    /** Điểm món tối thiểu để tính là "phối được" (như kehoach.py ootd-nhan). */
    public const PHOI_DUOC = 2;

    /** Bậc điểm: outfit gần bằng điểm xoay vòng (như worker SCORE_BAND). */
    public const BAND = 3;

    private const SLUG = 'regex:/^[a-z0-9@_-]+$/';

    /**
     * shoe (bắt buộc), got=1 (sản phẩm có gót, ngoài nhóm cao gót), gu?, dip?, must_tag? (outfit phải mang),
     * prefer_first? (outfit mang hashtag này lên trước điểm: lô "Chọn giày theo Gu"), prefer_tags? (trùng >= 1 thì trước,
     * sau điểm), season? (hashtag mùa, cái đầu = đúng mùa, sau = mùa gần), skip_tags?, exclude? / recent? (id, phẩy),
     * limit (mặc định 50).
     * Thứ tự: điểm gu âm sau -> điểm dịp âm sau -> đã dùng gần đây (recent) sau -> có prefer_first trước -> bậc điểm gu
     * giảm -> bậc điểm dịp giảm -> trùng prefer_tags trước -> đúng mùa / mùa gần / khác. Outfit có món bị cấm (theo gu,
     * dịp hoặc chung) bị bỏ. Không có gu: điểm dịp làm điểm xếp hạng; không có cả hai: điểm chung.
     * Trả các outfit tới hết hạng (tier) chứa outfit thứ "limit": worker tự xếp tiếp trong cùng hạng (lâu chưa dùng, ngẫu nhiên).
     */
    public function ranked(Request $request): JsonResponse
    {
        $data = $request->validate([
            'shoe' => ['required', 'string', 'max:60', self::SLUG],
            'got' => ['nullable', 'boolean'],
            'gu' => ['nullable', 'string', 'max:40'],
            'dip' => ['nullable', 'string', 'max:40'],
            'must_tag' => ['nullable', 'string', 'max:60'],
            'prefer_first' => ['nullable', 'string', 'max:60'],
            'prefer_tags' => ['nullable', 'string', 'max:500'],
            'season' => ['nullable', 'string', 'max:200'],
            'skip_tags' => ['nullable', 'string', 'max:500'],
            'exclude' => ['nullable', 'string', 'max:20000'],
            'recent' => ['nullable', 'string', 'max:20000'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
        ]);
        $user = $request->user();
        $shoe = OutfitScorer::shoe($data['shoe'], $request->boolean('got'));
        (new OutfitScorer($user))->ensureFresh($shoe);

        $gu = self::tag($data['gu'] ?? null);
        $dip = self::tag($data['dip'] ?? null);
        $mainCtx = $gu ?? $dip ?? '';
        $preferFirst = self::tag($data['prefer_first'] ?? null);
        $preferTags = self::tags($data['prefer_tags'] ?? null);
        $season = self::tags($data['season'] ?? null);
        $recent = array_flip(self::ids($data['recent'] ?? null));

        $query = $this->candidates($request, $shoe)
            ->when(self::tag($data['must_tag'] ?? null), fn ($q, $tag) => $q->whereHas('hashtags', fn ($h) => $h->where('name', $tag)))
            ->when(self::tags($data['skip_tags'] ?? null), fn ($q, $tags) => $q->whereDoesntHave('hashtags', fn ($h) => $h->whereIn('name', $tags)))
            ->when(self::ids($data['exclude'] ?? null), fn ($q, $ids) => $q->whereNotIn('outfits.id', $ids));
        $ids = $query->pluck('outfits.id')->all();

        $scores = $this->scores($shoe['key'], $ids, array_filter([$gu, $dip]));
        $flags = $this->tagsOf($ids, array_values(array_filter([$preferFirst, ...$preferTags, ...$season])));

        $rows = [];
        foreach ($ids as $id) {
            [$main, $mainHits] = $scores($id, $mainCtx);
            [$dipScore, $dipHits] = $dip && $gu ? $scores($id, $dip) : [null, null];
            if ($main <= OutfitScorer::FORBIDDEN_AT || ($dipScore !== null && $dipScore <= OutfitScorer::FORBIDDEN_AT)) {
                continue;
            }
            $tags = $flags[$id] ?? [];
            $seasonRank = isset($season[0]) && in_array($season[0], $tags, true) ? 0 : (array_intersect(array_slice($season, 1), $tags) ? 1 : 2);
            $rows[] = [
                'id' => $id,
                'score_gu' => $main,
                'hits_gu' => $mainHits,
                'score_dip' => $dipScore,
                'hits_dip' => $dipHits,
                'rank' => [
                    $main < 0 ? 1 : 0,
                    $dipScore !== null && $dipScore < 0 ? 1 : 0,
                    isset($recent[$id]) ? 1 : 0,
                    $preferFirst && ! in_array($preferFirst, $tags, true) ? 1 : 0,
                    -(int) floor($main / self::BAND),
                    -(int) floor(($dipScore ?? 0) / self::BAND),
                    $preferTags && ! array_intersect($preferTags, $tags) ? 1 : 0,
                    $seasonRank,
                ],
            ];
        }
        usort($rows, fn ($a, $b) => $a['rank'] <=> $b['rank'] ?: $a['id'] <=> $b['id']);

        // Cắt tới hết hạng chứa outfit thứ limit
        $limit = (int) ($data['limit'] ?? 50);
        $picked = [];
        $tier = 0;
        foreach ($rows as $i => $row) {
            if ($i > 0 && $row['rank'] !== $rows[$i - 1]['rank']) {
                if (count($picked) >= $limit) {
                    break;
                }
                $tier++;
            }
            $picked[] = $row + ['tier' => $tier];
        }

        $models = Outfit::query()->with(['hashtags', 'user:id,name'])->whereIn('id', array_column($picked, 'id'))->get()->keyBy('id');

        return response()->json([
            'data' => array_map(fn ($row) => [
                ...OutfitApiController::present($models[$row['id']]),
                'score_gu' => $row['score_gu'], 'hits_gu' => $row['hits_gu'],
                'score_dip' => $row['score_dip'], 'hits_dip' => $row['hits_dip'],
                'recent' => $row['rank'][2] === 1, 'tier' => $row['tier'],
            ], $picked),
            'meta' => ['shoe_key' => $shoe['key'], 'gu' => $gu, 'dip' => $dip, 'total' => count($rows)],
        ]);
    }

    /**
     * shoe, got?, tags (nhãn, phẩy) -> mỗi nhãn: tong (outfit mang nhãn), phoi_duoc (điểm món theo nhãn >= 2).
     */
    public function summary(Request $request): JsonResponse
    {
        $data = $request->validate([
            'shoe' => ['required', 'string', 'max:60', self::SLUG],
            'got' => ['nullable', 'boolean'],
            'tags' => ['required', 'string', 'max:1000'],
        ]);
        $shoe = OutfitScorer::shoe($data['shoe'], $request->boolean('got'));
        (new OutfitScorer($request->user()))->ensureFresh($shoe);

        $tags = self::tags($data['tags']);
        $ids = $this->candidates($request, $shoe)->pluck('outfits.id')->all();
        $has = $this->tagsOf($ids, $tags);
        $scores = $this->scores($shoe['key'], $ids, $tags);

        $result = [];
        foreach ($tags as $tag) {
            $tong = $ok = 0;
            foreach ($has as $id => $outfitTags) {
                if (in_array($tag, $outfitTags, true)) {
                    $tong++;
                    $ok += $scores($id, $tag)[0] >= self::PHOI_DUOC ? 1 : 0;
                }
            }
            $result[] = ['tag' => $tag, 'tong' => $tong, 'phoi_duoc' => $ok];
        }

        return response()->json(['data' => $result, 'meta' => ['shoe_key' => $shoe['key']]]);
    }

    /** Outfit của chủ token có ảnh gốc, không vi phạm luật cấm phối với loại giày. */
    private function candidates(Request $request, array $shoe): Builder
    {
        $user = $request->user();

        return $user->outfits()->getQuery()->whereNotNull('cover_path')
            ->withoutStylingConflicts($user->id, $shoe['ootd_shoes']);
    }

    /**
     * Hàm (id, nhãn) -> [điểm, chi tiết]: dòng nhãn nếu có, không thì dòng chung, không có nữa thì 0.
     *
     * @param  int[]  $ids
     * @param  string[]  $contexts
     */
    private function scores(string $key, array $ids, array $contexts): \Closure
    {
        $map = [];
        foreach (array_chunk($ids, 5000) as $chunk) {
            DB::table('outfit_shoe_scores')->where('shoe_key', $key)->whereIn('context', ['', ...$contexts])
                ->whereIn('outfit_id', $chunk)->get(['outfit_id', 'context', 'score', 'hits'])
                ->each(function ($r) use (&$map) {
                    $map[$r->outfit_id][$r->context] = [(int) $r->score, (string) $r->hits];
                });
        }

        return fn (int $id, string $context) => $map[$id][$context] ?? $map[$id][''] ?? [0, ''];
    }

    /**
     * Hashtag (trong $only) của từng outfit.
     *
     * @return array<int, string[]>
     */
    private function tagsOf(array $ids, array $only): array
    {
        if (! $ids || ! $only) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 5000) as $chunk) {
            DB::table('hashtag_outfit')->join('hashtags', 'hashtags.id', '=', 'hashtag_outfit.hashtag_id')
                ->whereIn('hashtag_outfit.outfit_id', $chunk)->whereIn('hashtags.name', $only)
                ->get(['hashtag_outfit.outfit_id', 'hashtags.name'])
                ->each(function ($r) use (&$out) {
                    $out[$r->outfit_id][] = $r->name;
                });
        }

        return $out;
    }

    private static function tag(?string $tag): ?string
    {
        $tag = Hashtag::normalize((string) $tag);

        return $tag === '' ? null : $tag;
    }

    /** @return string[] */
    private static function tags(?string $csv): array
    {
        return collect(preg_split('/[\s,]+/', (string) $csv))->map(fn ($t) => Hashtag::normalize($t))->filter()->unique()->values()->all();
    }

    /** @return int[] */
    private static function ids(?string $csv): array
    {
        return collect(explode(',', (string) $csv))->map(fn ($v) => (int) trim($v))->filter(fn ($v) => $v > 0)->unique()->values()->all();
    }
}
