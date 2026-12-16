<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Xếp outfit theo điểm hợp loại giày tính sẵn (a90-fe note/diem-outfit-theo-giay.txt, 2026-12-12): GU xếp hạng, DỊP chỉ
 * chặn. Dùng chung cho API worker phối đồ (GET /api/outfit-scores/ranked) và trang "Điểm theo giày" (/shoe-scores).
 */
class OutfitRanking
{
    /** Bậc điểm: outfit gần bằng điểm xoay vòng (như worker SCORE_BAND). */
    public const BAND = 3;

    /** Bảng trục nhãn (giống A51 App\Support\OneShoeLooks, worker GU_TAGS / DIP_TAGS). */
    public const GU = ['tieuthu', 'sangchanh', 'tretrung', 'nangdong', 'nutinh', 'sexy', 'streetstyle', 'thanhlich', 'basic', 'vintage', 'banhbeo', 'preppy'];

    public const DIP = ['dilam', 'henho', 'dutiec', 'dulich', 'dicafe', 'dichoi', 'dihoc', 'tet'];

    /**
     * Outfit của tài khoản (có ảnh gốc, không vi phạm luật cấm phối với giày) đã xếp. Mỗi dòng: id, score_gu, hits_gu,
     * score_dip, hits_dip, forbidden, recent, rank.
     * Thứ tự: điểm gu âm sau -> điểm dịp âm sau -> recent sau -> có prefer_first trước -> bậc điểm gu giảm -> bậc điểm dịp
     * giảm -> trùng prefer_tags trước -> đúng mùa / mùa gần / khác -> id. Outfit có món bị cấm: bỏ (keep_forbidden: để cuối).
     * Không có gu: điểm dịp làm điểm xếp hạng; không có cả hai: điểm chung.
     *
     * @param  array{gu?: ?string, dip?: ?string, must_tag?: ?string, prefer_first?: ?string, prefer_tags?: string[],
     *               season?: string[], skip_tags?: string[], exclude?: int[], recent?: int[], only?: int[], keep_forbidden?: bool}  $o
     * @return array<int, array>
     */
    public static function rank(User $user, array $shoe, array $o): array
    {
        (new OutfitScorer($user))->ensureFresh($shoe);

        $gu = $o['gu'] ?? null;
        $dip = $o['dip'] ?? null;
        $mainCtx = $gu ?? $dip ?? '';
        $preferFirst = $o['prefer_first'] ?? null;
        $preferTags = $o['prefer_tags'] ?? [];
        $season = $o['season'] ?? [];
        $recent = array_flip($o['recent'] ?? []);

        $base = $user->outfits()->getQuery()->whereNotNull('cover_path')
            ->when($o['must_tag'] ?? null, fn ($q, $tag) => $q->whereHas('hashtags', fn ($h) => $h->where('name', $tag)))
            ->when($o['skip_tags'] ?? [], fn ($q, $tags) => $q->whereDoesntHave('hashtags', fn ($h) => $h->whereIn('name', $tags)))
            ->when($o['exclude'] ?? [], fn ($q, $ids) => $q->whereNotIn('outfits.id', $ids))
            ->when(isset($o['only']), fn ($q) => $q->whereIn('outfits.id', $o['only']));
        $allowed = (clone $base)->withoutStylingConflicts($user->id, $shoe['ootd_shoes'])->pluck('outfits.id')->all();
        // keep_forbidden (trang xem): lấy cả outfit vi phạm luật cấm phối, đánh dấu forbidden
        $ids = empty($o['keep_forbidden']) ? $allowed : $base->pluck('outfits.id')->all();
        $allowedSet = array_flip($allowed);

        $scores = self::scores($shoe['key'], $ids, array_filter([$gu, $dip]));
        $flags = self::tagsOf($ids, array_values(array_filter([$preferFirst, ...$preferTags, ...$season])));

        $rows = [];
        foreach ($ids as $id) {
            [$main, $mainHits] = $scores($id, $mainCtx);
            [$dipScore, $dipHits] = $dip && $gu ? $scores($id, $dip) : [null, null];
            $forbidden = ! isset($allowedSet[$id]) || $main <= OutfitScorer::FORBIDDEN_AT
                || ($dipScore !== null && $dipScore <= OutfitScorer::FORBIDDEN_AT);
            if ($forbidden && empty($o['keep_forbidden'])) {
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
                'forbidden' => $forbidden,
                'recent' => isset($recent[$id]),
                'rank' => [
                    $forbidden ? 1 : 0,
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

        return $rows;
    }

    /**
     * Hàm (id, nhãn) -> [điểm, chi tiết]: dòng nhãn nếu có, không thì dòng chung, không có nữa thì 0.
     *
     * @param  int[]  $ids
     * @param  string[]  $contexts
     */
    public static function scores(string $key, array $ids, array $contexts): \Closure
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
    public static function tagsOf(array $ids, array $only): array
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
}
