<?php

namespace App\Support;

/**
 * So món / màu theo TỪNG DÒNG của mô tả outfit ("- Áo: ...", "- Chân váy: ...", "- Giày: ..."), không theo hashtag:
 * hashtag màu gồm cả giày / túi nên "áo trắng + jean + cao gót đỏ" cũng mang maudo (2026-12-17).
 * 1 cụm từ khớp 1 dòng khi dòng có ĐỦ các từ của cụm (nguyên từ, không cần liền nhau).
 */
class GarmentMatcher
{
    /** Nhãn dòng là quần áo. Dòng khác (túi, mũ, tất, phụ kiện...) chỉ xét khi cụm từ bắt đầu bằng món phụ kiện. */
    private const GARMENT = '/^(áo|quần|đầm|váy|chân váy|set|bộ|jumpsuit|yếm|khoác|blazer|vest|gile|cardigan|phần dưới|phần trên)(?![\p{L}\p{N}])/u';

    /** Không bao giờ xét: giày outfit gốc (được vẽ lại), tóc, bảng màu chung, tư thế. */
    private const IGNORE = '/^(giày|dép|boot|bốt|sandal|tóc|tông màu|màu|tạo dáng|tư thế|dáng|bối cảnh)(?![\p{L}\p{N}])/u';

    private const ACCESSORY = '/^(túi|mũ|nón|khăn|tất|vớ|kính|thắt lưng|trang sức|phụ kiện|băng đô|nơ|găng|quần tất)(?![\p{L}\p{N}])/u';

    /** Phần của tên outfit là giày: bỏ khi so với tên. */
    private const SHOE_PART = '/(?<![\p{L}\p{N}])(giày|dép|boot|bốt|sandal|sneaker|slingback|mule|loafer|cao gót|búp bê|guốc|mary jane|sục)(?![\p{L}\p{N}])/u';

    /**
     * null = không khớp; 0 = khớp cả trong tên outfit (món chính); 1 = chỉ khớp trong mô tả.
     *
     * @param  string[]  $mon  1 trong các cụm (HOẶC)
     * @param  string[]  $mau  1 trong các màu (HOẶC), cùng dòng với món; không có $mon: trên món quần áo bất kỳ
     * @param  string[]  $tranh  có cụm nào thì bỏ outfit
     */
    public static function match(string $title, ?string $items, array $mon, array $mau, array $tranh): ?int
    {
        $parts = array_values(array_filter(array_map([self::class, 'norm'], preg_split('/\s\+\s/u', $title)),
            fn ($p) => $p !== '' && ! preg_match(self::SHOE_PART, $p)));
        $garments = $others = [];
        foreach (preg_split('/\R/u', (string) $items) as $line) {
            $line = self::norm(ltrim(trim($line), "-•* \t"));
            if ($line === '' || preg_match(self::IGNORE, $line)) {
                continue;
            }
            preg_match(self::GARMENT, $line) ? $garments[] = $line : $others[] = $line;
        }

        foreach ($tranh as $t) {
            if (self::any([...$parts, ...self::pool($t, $garments, $others)], [$t], [])) {
                return null;
            }
        }
        if (! $mon && ! $mau) {
            return 0;
        }
        $inTitle = self::any($parts, $mon, $mau);
        if ($inTitle) {
            return 0;
        }
        if (! $mon) {
            return self::any($garments, [], $mau) ? 1 : null;
        }
        foreach ($mon as $m) {
            if (self::any(self::pool($m, $garments, $others), [$m], $mau)) {
                return 1;
            }
        }

        return null;
    }

    /** Chữ thường, gộp khoảng trắng, giữ dấu tiếng Việt. */
    public static function norm(string $text): string
    {
        $text = class_exists(\Normalizer::class) ? (\Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text) : $text;

        return trim(preg_replace('/\s+/u', ' ', mb_strtolower($text)));
    }

    private static function pool(string $phrase, array $garments, array $others): array
    {
        return preg_match(self::ACCESSORY, $phrase) ? [...$garments, ...$others] : $garments;
    }

    /** Có dòng nào chứa 1 cụm $phrases (rỗng = bỏ qua) VÀ 1 màu $colors (rỗng = bỏ qua). */
    private static function any(array $lines, array $phrases, array $colors): bool
    {
        foreach ($lines as $line) {
            if ((! $phrases || self::hasOne($line, $phrases)) && (! $colors || self::hasOne($line, $colors))) {
                return true;
            }
        }

        return false;
    }

    private static function hasOne(string $line, array $phrases): bool
    {
        foreach ($phrases as $phrase) {
            $ok = true;
            foreach (explode(' ', $phrase) as $word) {
                if (! preg_match('/(?<![\p{L}\p{N}])'.preg_quote($word, '/').'(?![\p{L}\p{N}])/u', $line)) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                return true;
            }
        }

        return false;
    }

    /** 2 tên outfit gần như 1 bộ ("Áo dài đỏ + quạt đỏ" / "Áo dài đỏ đô + quạt đỏ"): trùng >= 80% số từ. */
    public static function similar(string $a, string $b): bool
    {
        [$x, $y] = [self::words($a), self::words($b)];
        $union = count(array_unique([...$x, ...$y]));

        return $union > 0 && count(array_intersect($x, $y)) / $union >= 0.8;
    }

    private static function words(string $title): array
    {
        preg_match_all('/[\p{L}\p{N}]+/u', self::norm($title), $m);

        return array_values(array_unique($m[0]));
    }
}
