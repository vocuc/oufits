<?php

namespace Tests\Feature;

use App\Models\Outfit;
use App\Models\User;
use App\Support\GarmentMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Tìm bộ đồ cho cả bài theo món / màu (lệnh lập kế hoạch chọn bộ đồ, 2026-12-17). */
class OutfitSearchApiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*/shoe-types' => Http::response(['data' => [
            ['tag' => 'giaycaogot', 'ten' => 'Cao gót', 'nhom' => 'giaycaogot', 'cung_nghia' => ['caogot']],
            ['tag' => 'giaymule', 'ten' => 'Mule', 'nhom' => 'giaymule', 'cung_nghia' => ['mule']],
        ]])]);
        $this->user = User::factory()->create();
    }

    private function outfit(string $title, string $items, array $tags = [], bool $cover = true): Outfit
    {
        $o = $this->user->outfits()->create(['title' => $title, 'items' => $items]);
        $o->syncHashtags($tags);
        $o->forceFill(['cover_path' => $cover ? "covers/{$o->id}.jpg" : null])->save();

        return $o;
    }

    private function search(array $body)
    {
        return $this->withToken($this->user->issueApiToken())->postJson('/api/outfit-search', $body)->assertOk();
    }

    public function test_color_counts_on_garments_not_on_shoes_or_bags(): void
    {
        $dress = $this->outfit('Đầm đỏ ôm', "- Đầm: đầm ôm màu đỏ.\n- Giày: cao gót đen.", ['maudo']);
        $detail = $this->outfit('Set ren', "- Áo: áo ren đỏ đô.\n- Túi: túi đen.", ['maudo']);
        $this->outfit('Áo trắng + jean + cao gót đỏ', "- Áo: áo trắng.\n- Quần: jean xanh.\n- Giày: cao gót đỏ.\n- Túi: túi đỏ.", ['maudo']);

        $res = $this->search(['mau' => ['Đỏ'], 'shoes' => [['shoe' => 'giaymule']]]);
        $this->assertSame([$dress->id, $detail->id], $res->json('data.*.id'));
        $this->assertSame([true, false], $res->json('data.*.main'), 'Món chính nằm trong tên đứng trước');
        $this->assertSame(['total' => 2, 'per_shoe' => ['giaymule' => 2]], $res->json('meta'));
    }

    public function test_item_phrase_needs_all_words_on_one_line_and_avoid_drops(): void
    {
        $wide = $this->outfit('Áo thun + jean', "- Áo: áo thun.\n- Quần: jean xanh ống rất rộng.");
        $this->outfit('Đầm corset', "- Đầm: corset.\n- Giày: hợp quần ống rộng.");
        $this->outfit('Hoodie + short', "- Quần: quần short ống rộng.");
        $this->outfit('Áo tay rộng + quần bó', "- Áo: tay rộng.\n- Quần: quần bó ống côn.");

        $this->assertSame([$wide->id], $this->search(['mon' => ['quần ống rộng'], 'tranh' => ['quần short']])->json('data.*.id'));
        // Món phụ kiện: xét cả dòng khăn / túi
        $this->assertSame(1, GarmentMatcher::match('Áo', "- Áo: áo len.\n- Khăn: khăn len đỏ", ['khăn len'], ['đỏ'], []));
        $this->assertNull(GarmentMatcher::match('Áo', "- Áo: áo len.\n- Tất: tất ren", ['ren'], [], []));
    }

    public function test_tags_season_exclude_scores_and_forbidden_per_shoe(): void
    {
        $this->user->stylingRules()->create(['shoe_type' => 'giaymule', 'dimension' => 'outer', 'value' => 'aolen', 'relation' => 'best',
            'source' => 'user', 'is_confirmed' => true, 'score' => 0.5]);
        $this->user->stylingRules()->create(['shoe_type' => 'giaycaogot', 'dimension' => 'outer', 'value' => 'aolen', 'relation' => 'avoid',
            'source' => 'user', 'is_confirmed' => true, 'score' => 0.5]);
        $knit = $this->outfit('Áo len kem', '- Áo: len', ['nutinh', 'aolen', 'thudong']);
        $plain = $this->outfit('Áo sơ mi trắng', '- Áo: sơ mi', ['nutinh']);
        $used = $this->outfit('Váy hoa', '- Váy: hoa', ['nutinh']);
        $this->outfit('Áo hai dây', '- Áo: hai dây', ['nutinh', 'xuanhe']);
        $this->outfit('Không ảnh', '- Áo: a', ['nutinh'], false);
        $this->outfit('Khác gu', '- Áo: a', ['sexy']);

        $body = ['tags' => ['nutinh'], 'season' => ['thudong', 'xuanthu'], 'exclude' => [$used->id], 'gu' => 'nutinh',
            'shoes' => [['shoe' => 'giaymule'], ['shoe' => 'giaycaogot']]];
        $data = collect($this->search($body)->json('data'))->keyBy('id');
        $this->assertEqualsCanonicalizing([$knit->id, $plain->id], $data->keys()->all());
        $this->assertSame(['giaymule'], array_keys($data[$knit->id]['shoes']), 'Cao gót bị cấm đi với áo len');
        $this->assertSame(2, $data[$knit->id]['shoes']['giaymule']['score']);
        $this->assertSame(['giaymule', 'giaycaogot'], array_keys($data[$plain->id]['shoes']));

        // ids (worker lấy bộ được giao): đúng thứ tự, bộ bị cấm với giày thì không trả
        $this->assertSame([$used->id, $plain->id], $this->search(['ids' => [$used->id, $knit->id, $plain->id, 99999],
            'shoes' => [['shoe' => 'giaycaogot']]])->json('data.*.id'));
        $this->assertSame([$used->id, $knit->id], $this->search(['ids' => [$used->id, $knit->id]])->json('data.*.id'));
    }

    public function test_near_duplicates_limit_and_private_to_owner(): void
    {
        $a = $this->outfit('Áo dài organza đỏ hoa nổi + quần lụa đỏ + quạt đỏ', '- Áo: đỏ');
        $this->outfit('Áo dài organza đỏ đô hoa nổi + quần lụa đỏ + quạt đỏ', '- Áo: đỏ');
        $b = $this->outfit('Đầm nhung đỏ', '- Đầm: đỏ');
        $this->outfit('Áo tweed đỏ', '- Áo: đỏ');
        $other = User::factory()->create()->outfits()->create(['title' => 'Đầm đỏ', 'items' => '- Đầm: đỏ']);
        $other->forceFill(['cover_path' => 'x'])->save();

        $res = $this->search(['mau' => ['đỏ'], 'limit' => 2]);
        $this->assertSame([$a->id, $b->id], $res->json('data.*.id'));
        $this->assertSame(4, $res->json('meta.total'));
        $this->postJson('/api/outfit-search', [], ['Authorization' => 'Bearer sai'])->assertUnauthorized();
        $this->withToken($this->user->issueApiToken())->postJson('/api/outfit-search', ['shoes' => [['shoe' => 'giayla']]])->assertStatus(422);
    }
}
