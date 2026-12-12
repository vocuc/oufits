<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\OutfitScoreApiController;
use App\Models\Hashtag;
use App\Models\Outfit;
use App\Support\OutfitRanking;
use App\Support\OutfitScorer;
use App\Support\ShoeTypes;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Trang "Điểm theo giày" (2026-12-12, a90-fe note/diem-outfit-theo-giay.txt): outfit của mình xếp theo điểm hợp loại giày
 * tính sẵn, đúng thứ tự worker phối đồ chọn (gu xếp hạng, dịp chỉ chặn), kèm món được cộng / trừ điểm.
 */
class ShoeScoreController extends Controller
{
    public const PER_PAGE = 40;

    public function index(Request $request)
    {
        $types = DB::table('shoe_types')->orderBy('nhom')->orderBy('tag')->get(['tag', 'ten', 'nhom']);
        if ($types->isEmpty()) {
            try {
                ShoeTypes::sync();
                $types = DB::table('shoe_types')->orderBy('nhom')->orderBy('tag')->get(['tag', 'ten', 'nhom']);
            } catch (Throwable) {
                // A51 không trả lời: trang báo chưa có loại giày
            }
        }
        $data = $request->validate([
            'shoe' => ['nullable', Rule::in($types->pluck('tag'))],
            'got' => ['nullable', 'boolean'],
            'gu' => ['nullable', Rule::in(OutfitRanking::GU)],
            'dip' => ['nullable', Rule::in(OutfitRanking::DIP)],
            'tag' => ['nullable', 'string', 'max:60'],
            'cam' => ['nullable', 'boolean'],
        ]);
        $view = ['types' => $types, 'gus' => OutfitRanking::GU, 'dips' => OutfitRanking::DIP, 'filters' => $data];
        if ($types->isEmpty()) {
            return view('shoe-scores.index', $view + ['shoe' => null]);
        }

        $shoe = OutfitScorer::shoe($data['shoe'] ?? $types->first()->tag, $request->boolean('got'));
        $gu = $data['gu'] ?? null;
        $dip = $data['dip'] ?? null;
        $tag = Hashtag::normalize((string) ($data['tag'] ?? '')) ?: null;
        $rows = OutfitRanking::rank($request->user(), $shoe, [
            'gu' => $gu, 'dip' => $dip, 'must_tag' => $tag, 'keep_forbidden' => $request->boolean('cam'),
        ]);

        $stats = ['tong' => count($rows), 'phoi_duoc' => 0, 'thuong' => 0, 'am' => 0, 'cam' => 0];
        foreach ($rows as $r) {
            $key = $r['forbidden'] ? 'cam' : ($r['score_gu'] >= OutfitScoreApiController::PHOI_DUOC ? 'phoi_duoc' : ($r['score_gu'] < 0 ? 'am' : 'thuong'));
            $stats[$key]++;
        }

        $page = LengthAwarePaginator::resolveCurrentPage();
        $pageRows = array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        $models = Outfit::query()->with('hashtags')->whereIn('id', array_column($pageRows, 'id'))->get()->keyBy('id');
        $items = collect($pageRows)->map(fn ($r, $i) => $r + ['outfit' => $models[$r['id']], 'pos' => ($page - 1) * self::PER_PAGE + $i + 1]);
        $paginator = (new LengthAwarePaginator($items, count($rows), self::PER_PAGE, $page))
            ->withPath(route('shoe-scores.index'))->withQueryString();

        return view('shoe-scores.index', $view + [
            'shoe' => $shoe, 'gu' => $gu, 'dip' => $dip, 'tag' => $tag, 'stats' => $stats, 'items' => $paginator,
            'built' => DB::table('outfit_score_versions')->where('user_id', $request->user()->id)->where('shoe_key', $shoe['key'])->value('built_at'),
        ]);
    }

    /** "damong+2, aolen-3" -> [[damong, 2], [aolen, -3]] */
    public static function hits(?string $hits): array
    {
        return collect(explode(', ', (string) $hits))->filter()
            ->map(fn ($h) => preg_match('/^(.+?)([+-]\d+)$/', $h, $m) ? [$m[1], (int) $m[2]] : [$h, 0])->values()->all();
    }
}
