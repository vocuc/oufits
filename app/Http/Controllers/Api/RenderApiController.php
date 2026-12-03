<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OutfitRating;
use App\Models\OutfitRender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Ảnh gốc của lô phối đồ (worker phối đồ gửi lên).
 *   POST /api/renders (multipart) image, outfit_id, a51_user_id?, a51_product_id?, a51_product_name?, a51_batch_id?, a51_output_id?
 *   GET  /api/renders/used-outfits?a51_product_id=&a51_user_id=   -> outfit đã dùng cho đôi giày đó (không lặp outfit)
 *   DELETE /api/renders?confirm=xoa-het-anh   -> xoá HẾT ảnh Thư viện ảnh của tài khoản (cả file gốc + thumbnail trên disk)
 */
class RenderApiController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:20480'],
            'outfit_id' => ['required', 'integer', Rule::exists('outfits', 'id')->where('user_id', $user->id)],
            'a51_user_id' => ['nullable', 'integer'],
            'a51_product_id' => ['nullable', 'integer'],
            'a51_product_name' => ['nullable', 'string', 'max:255'],
            'a51_batch_id' => ['nullable', 'integer'],
            'a51_output_id' => ['nullable', 'integer'],
        ]);
        [$path, $thumb] = OutfitRender::storeImage($user->id, $request->file('image'));
        $render = OutfitRender::query()->create([
            ...collect($data)->except('image')->all(),
            'user_id' => $user->id, 'image_path' => $path, 'thumb_path' => $thumb,
        ]);

        return response()->json(['data' => [...$render->toArray(), 'url' => $render->url()]], 201);
    }

    /**
     * Xoá hết ảnh Thư viện ảnh của tài khoản (người dùng yêu cầu 2026-12-03: worker phối đồ v2 không còn gửi ảnh lên).
     * Xoá từng dòng để OutfitRender::booted xoá cả file ảnh gốc + thumbnail trên S3. Điểm chấm (outfit_ratings) giữ lại,
     * render_id -> null.
     */
    public function destroyAll(Request $request): JsonResponse
    {
        if ($request->query('confirm') !== 'xoa-het-anh') {
            throw ValidationException::withMessages(['confirm' => 'Thêm ?confirm=xoa-het-anh để xoá hết ảnh Thư viện ảnh.']);
        }
        $deleted = 0;
        OutfitRender::query()->where('user_id', $request->user()->id)->orderBy('id')
            ->chunkById(100, function ($renders) use (&$deleted) {
                foreach ($renders as $render) {
                    $render->delete();
                    $deleted++;
                }
            });

        return response()->json(['data' => ['renders' => $deleted]]);
    }

    public function usedOutfits(Request $request): JsonResponse
    {
        $data = $request->validate([
            'a51_product_id' => ['required', 'integer'],
            'a51_user_id' => ['nullable', 'integer'],
        ]);
        $ids = OutfitRender::query()->where('user_id', $request->user()->id)
            ->where('a51_product_id', $data['a51_product_id'])
            ->when(isset($data['a51_user_id']), fn ($q) => $q->where('a51_user_id', $data['a51_user_id']))
            ->distinct()->orderBy('outfit_id')->pluck('outfit_id');

        return response()->json(['data' => $ids]);
    }

    /** GET /api/outfit-ratings?min=&max= : điểm chủ shop đã chấm (lưu bền, kể cả ảnh đã xoá), mới nhất trước. */
    public function ratings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'min' => ['nullable', 'integer', 'min:1', 'max:10'],
            'max' => ['nullable', 'integer', 'min:1', 'max:10'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);
        $rows = OutfitRating::query()->where('user_id', $request->user()->id)
            ->when(isset($data['min']), fn ($q) => $q->where('rating', '>=', $data['min']))
            ->when(isset($data['max']), fn ($q) => $q->where('rating', '<=', $data['max']))
            ->with('outfit:id,title,items')->latest('updated_at')->limit((int) ($data['limit'] ?? 200))->get()
            ->map(fn (OutfitRating $r) => [
                'outfit_id' => $r->outfit_id, 'title' => $r->outfit?->title, 'items' => $r->outfit?->items,
                'rating' => $r->rating, 'render_id' => $r->render_id, 'a51_product_id' => $r->a51_product_id,
                'rated_at' => $r->updated_at,
            ]);

        return response()->json(['data' => $rows]);
    }
}
