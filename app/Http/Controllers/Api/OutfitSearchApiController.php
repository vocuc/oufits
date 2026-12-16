<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Hashtag;
use App\Models\Outfit;
use App\Support\GarmentMatcher;
use App\Support\OutfitRanking;
use App\Support\OutfitScorer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/outfit-search: danh sách bộ đồ RÚT GỌN cho 1 bài (2026-12-17). Lệnh lập kế hoạch đọc danh sách này rồi tự chọn
 * bộ cho từng đôi giày; worker phối đồ gọi với "ids" để lấy lại bộ đã được giao. Chỉ đọc, outfit của chủ token có ảnh gốc.
 *
 * Body:
 *   shoes    [{shoe, got?}] tối đa 8 loại giày của bài (bỏ trống = bài không gắn giày: chỉ lọc + đúng mùa trước)
 *   gu, dip  nhãn xếp hạng / chặn như /outfit-scores/ranked
 *   tags     hashtag BẮT BUỘC có đủ; skip_tags = hashtag phải không có
 *   mon, mau, tranh  cụm từ tiếng Việt CÓ DẤU so theo từng dòng món (GarmentMatcher): mon / mau = có 1 trong các cụm
 *   season   hashtag mùa dùng được, cái đầu = đúng mùa; outfit chỉ gắn mùa KHÁC bị bỏ
 *   exclude  id bỏ; ids = chỉ các id này (trả đúng thứ tự, không lọc trùng, không giới hạn)
 *   limit    mặc định 20
 * Trả: data = outfit + shoes {khoá giày: {score, dip, rank}} (giày không có trong shoes = không phối được), main = khớp món
 * chính trong tên; meta.total = số bộ đúng yêu cầu, meta.per_shoe = số bộ phối được từng loại giày.
 */
class OutfitSearchApiController extends Controller
{
    private const SEASONS = ['thudong', 'xuanhe', 'xuanthu'];

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'shoes' => ['nullable', 'array', 'max:8'],
            'shoes.*.shoe' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9@_-]+$/'],
            'shoes.*.got' => ['nullable', 'boolean'],
            'gu' => ['nullable', 'string', 'max:40'],
            'dip' => ['nullable', 'string', 'max:40'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'ids' => ['nullable', 'array', 'max:200'],
            'exclude' => ['nullable', 'array', 'max:5000'],
            'ids.*' => ['integer'],
            'exclude.*' => ['integer'],
            ...collect(['tags', 'skip_tags', 'season', 'mon', 'mau', 'tranh'])->flatMap(fn ($k) => [
                $k => ['nullable', 'array', 'max:20'], "{$k}.*" => ['string', 'max:60']])->all(),
        ]);
        $user = $request->user();
        $slugs = fn (string $k) => collect($data[$k] ?? [])->map(fn ($t) => Hashtag::normalize($t))->filter()->unique()->values()->all();
        $phrases = fn (string $k) => collect($data[$k] ?? [])->map([GarmentMatcher::class, 'norm'])->filter()->unique()->values()->all();
        [$tags, $skip, $season] = [$slugs('tags'), $slugs('skip_tags'), $slugs('season')];
        [$mon, $mau, $tranh] = [$phrases('mon'), $phrases('mau'), $phrases('tranh')];
        $ids = $data['ids'] ?? null;
        $otherSeasons = $season ? array_values(array_diff(self::SEASONS, $season)) : [];

        $query = $user->outfits()->getQuery()->whereNotNull('cover_path')
            ->withoutStylingConflicts($user->id)
            ->when($ids !== null, fn ($q) => $q->whereIn('outfits.id', $ids))
            ->when($data['exclude'] ?? [], fn ($q, $ex) => $q->whereIntegerNotInRaw('outfits.id', $ex))
            ->when($skip, fn ($q) => $q->whereDoesntHave('hashtags', fn ($h) => $h->whereIn('name', $skip)))
            // Outfit chỉ gắn mùa khác: bỏ; không gắn mùa nào thì giữ
            ->when($otherSeasons, fn ($q) => $q->where(fn ($w) => $w->whereDoesntHave('hashtags', fn ($h) => $h->whereIn('name', $otherSeasons))
                ->orWhereHas('hashtags', fn ($h) => $h->whereIn('name', $season))));
        foreach ($tags as $tag) {
            $query->whereHas('hashtags', fn ($h) => $h->where('name', $tag));
        }

        $main = []; // id => 0 món chính trong tên / 1 chỉ trong mô tả
        $titles = [];
        foreach ($query->orderBy('outfits.id')->get(['outfits.id', 'title', 'items']) as $o) {
            $hit = GarmentMatcher::match((string) $o->title, $o->items, $mon, $mau, $tranh);
            if ($hit !== null) {
                $main[$o->id] = $hit;
                $titles[$o->id] = (string) $o->title;
            }
        }

        // Xếp theo từng loại giày
        $gu = Hashtag::normalize((string) ($data['gu'] ?? '')) ?: null;
        $dip = Hashtag::normalize((string) ($data['dip'] ?? '')) ?: null;
        $lists = $scores = $perShoe = [];
        foreach ($data['shoes'] ?? [] as $s) {
            $shoe = OutfitScorer::shoe($s['shoe'], (bool) ($s['got'] ?? false));
            if (isset($lists[$shoe['key']])) {
                continue;
            }
            $rows = $main ? OutfitRanking::rank($user, $shoe, ['gu' => $gu, 'dip' => $dip, 'season' => $season, 'only' => array_keys($main)]) : [];
            $perShoe[$shoe['key']] = count($rows);
            foreach ($rows as $n => $row) {
                $scores[$row['id']][$shoe['key']] = ['score' => $row['score_gu'], 'dip' => $row['score_dip'], 'rank' => $n + 1];
            }
            // Món chính nằm trong tên trước, rồi giữ thứ tự điểm
            usort($rows, fn ($a, $b) => $main[$a['id']] <=> $main[$b['id']]);
            $lists[$shoe['key']] = array_column($rows, 'id');
        }
        if (empty($data['shoes'])) {
            $seasonal = $season ? OutfitRanking::tagsOf(array_keys($main), [$season[0]]) : [];
            $all = array_keys($main);
            usort($all, fn ($a, $b) => [$main[$a], isset($seasonal[$a]) ? 0 : 1] <=> [$main[$b], isset($seasonal[$b]) ? 0 : 1] ?: $a <=> $b);
            $lists['*'] = $all;
        }

        if ($ids !== null) {
            $known = array_flip(array_merge([], ...array_values($lists)));
            $picked = array_values(array_filter(array_unique($ids), fn ($id) => isset($known[$id])));
        } else {
            $picked = $this->roundRobin($lists, $titles, (int) ($data['limit'] ?? 20));
        }
        $models = Outfit::query()->with(['hashtags', 'user:id,name'])->whereIn('id', $picked)->get()->keyBy('id');

        return response()->json([
            'data' => array_map(fn ($id) => [...OutfitApiController::present($models[$id]), 'main' => $main[$id] === 0,
                'shoes' => (object) ($scores[$id] ?? [])], $picked),
            'meta' => ['total' => count($main), 'per_shoe' => (object) $perShoe],
        ]);
    }

    /**
     * Lần lượt mỗi loại giày góp 1 bộ tốt nhất của nó (loại giày nào cũng có đồ để chọn), bỏ bộ gần giống bộ đã lấy.
     *
     * @param  array<string, int[]>  $lists
     * @param  array<int, string>  $titles
     * @return int[]
     */
    private function roundRobin(array $lists, array $titles, int $limit): array
    {
        $picked = $seen = [];
        while (count($picked) < $limit && array_filter($lists)) {
            foreach ($lists as &$list) {
                while ($list) {
                    $id = array_shift($list);
                    if (isset($seen[$id])) {
                        continue;
                    }
                    $seen[$id] = true;
                    foreach ($picked as $p) {
                        if (GarmentMatcher::similar($titles[$p], $titles[$id])) {
                            continue 2;
                        }
                    }
                    $picked[] = $id;
                    break;
                }
                if (count($picked) >= $limit) {
                    break;
                }
            }
            unset($list);
        }

        return $picked;
    }
}
