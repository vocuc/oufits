<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Hashtag;
use App\Models\Outfit;
use App\Support\OutfitRanking;
use App\Support\OutfitScorer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
        $shoe = OutfitScorer::shoe($data['shoe'], $request->boolean('got'));
        $gu = self::tag($data['gu'] ?? null);
        $dip = self::tag($data['dip'] ?? null);
        $rows = OutfitRanking::rank($request->user(), $shoe, [
            'gu' => $gu, 'dip' => $dip,
            'must_tag' => self::tag($data['must_tag'] ?? null),
            'prefer_first' => self::tag($data['prefer_first'] ?? null),
            'prefer_tags' => self::tags($data['prefer_tags'] ?? null),
            'season' => self::tags($data['season'] ?? null),
            'skip_tags' => self::tags($data['skip_tags'] ?? null),
            'exclude' => self::ids($data['exclude'] ?? null),
            'recent' => self::ids($data['recent'] ?? null),
        ]);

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
                'recent' => $row['recent'], 'tier' => $row['tier'],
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
        $user = $request->user();
        $ids = $user->outfits()->getQuery()->whereNotNull('cover_path')
            ->withoutStylingConflicts($user->id, $shoe['ootd_shoes'])->pluck('outfits.id')->all();
        $has = OutfitRanking::tagsOf($ids, $tags);
        $scores = OutfitRanking::scores($shoe['key'], $ids, $tags);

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
