<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Loại giày dùng chung A51 + OOTD (A51 GET /shoe-types), lưu bảng shoe_types. Tag chưa có thì tự đồng bộ lại từ A51.
 */
class ShoeTypes
{
    /** @return array{tag: string, ten: ?string, nhom: string, cung_nghia: string[]}|null */
    public static function find(string $tag): ?array
    {
        return self::row($tag) ?? (self::sync() ? self::row($tag) : null);
    }

    /** Đồng bộ toàn bộ từ A51; trả số loại giày. Lỗi mạng: RuntimeException. */
    public static function sync(): int
    {
        $response = Http::acceptJson()->timeout(30)->get(rtrim((string) config('services.a51.api_url'), '/').'/shoe-types');
        $types = $response->successful() ? $response->json('data') : null;
        if (! is_array($types)) {
            throw new RuntimeException('Không đọc được danh sách loại giày A51: HTTP '.$response->status());
        }
        $now = now();
        $rows = collect($types)->filter(fn ($t) => ! empty($t['tag']) && ! empty($t['nhom']))->map(fn ($t) => [
            'tag' => $t['tag'], 'ten' => $t['ten'] ?? null, 'nhom' => $t['nhom'],
            'cung_nghia' => json_encode(array_values($t['cung_nghia'] ?? [])), 'created_at' => $now, 'updated_at' => $now,
        ])->values()->all();
        DB::table('shoe_types')->upsert($rows, ['tag'], ['ten', 'nhom', 'cung_nghia', 'updated_at']);

        return count($rows);
    }

    private static function row(string $tag): ?array
    {
        $row = DB::table('shoe_types')->where('tag', $tag)->first();

        return $row ? [
            'tag' => $row->tag, 'ten' => $row->ten, 'nhom' => $row->nhom,
            'cung_nghia' => array_values(json_decode($row->cung_nghia ?? '[]', true) ?: []),
        ] : null;
    }
}
