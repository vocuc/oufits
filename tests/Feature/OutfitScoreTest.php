<?php

namespace Tests\Feature;

use App\Models\Outfit;
use App\Models\StylingRule;
use App\Models\User;
use App\Support\OutfitScorer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Điểm outfit theo loại giày tính sẵn (a90-fe note/diem-outfit-theo-giay.txt, 2026-12-12). */
class OutfitScoreTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*/shoe-types' => Http::response(['data' => [
            ['tag' => 'giaycaogot', 'ten' => 'Cao gót', 'nhom' => 'giaycaogot', 'cung_nghia' => ['caogot']],
            ['tag' => 'giayslingback', 'ten' => 'Slingback', 'nhom' => 'giaycaogot', 'cung_nghia' => ['slingback']],
            ['tag' => 'giaymule', 'ten' => 'Mule', 'nhom' => 'giaymule', 'cung_nghia' => ['mule']],
        ]])]);
        $this->user = User::factory()->create();
    }

    private function outfit(array $tags, bool $cover = true): Outfit
    {
        $outfit = $this->user->outfits()->create(['title' => implode(' ', $tags), 'items' => '- a']);
        $outfit->syncHashtags($tags);
        if ($cover) {
            $outfit->forceFill(['cover_path' => 'covers/'.$outfit->id.'.jpg'])->save();
        }

        return $outfit;
    }

    private function rule(?string $shoe, string $value, string $relation, ?string $context = null, string $source = 'claude', bool $confirmed = false, string $dimension = 'outer'): StylingRule
    {
        return $this->user->stylingRules()->create([
            'shoe_type' => $shoe, 'context' => $context, 'dimension' => $dimension, 'value' => $value, 'relation' => $relation,
            'source' => $source, 'is_confirmed' => $confirmed, 'score' => 0.5,
        ]);
    }

    private function api(string $path, array $query)
    {
        return $this->withToken($this->user->issueApiToken())->getJson("/api/outfit-scores/{$path}?".http_build_query($query))->assertOk();
    }

    public function test_rule_table_priority_matches_worker(): void
    {
        $scorer = new OutfitScorer($this->user);
        $this->rule(null, 'aokhoac', 'good');                               // chung
        $this->rule('giaycaogot', 'aokhoac', 'best');                       // nhóm thắng chung
        $this->rule('giayslingback', 'aokhoac', 'avoid');                   // đúng loại thắng nhóm
        $this->rule('giayslingback', 'quanjean', 'best', source: 'claude');
        $this->rule('giayslingback', 'quanjean', 'good', source: 'user');   // cùng mức: user thắng claude
        $this->rule(null, 'vaybody', 'best', context: 'sexy');              // nhãn mọi giày
        $this->rule('giaycaogot', 'vaybody', 'avoid');                      // "tránh" của nhóm thắng nhãn mọi giày
        $this->rule('giayslingback', 'vaybody', 'good', context: 'sexy');   // giày x nhãn thắng tất cả
        $this->rule('giayslingback', 'tatcao', 'avoid', confirmed: true);   // tránh đã duyệt = cấm
        $this->rule(null, 'aolen', 'best', source: 'ootd_stats');           // bỏ qua
        $this->rule(null, 'aolen', 'best', dimension: 'other');             // bỏ qua

        $slingback = OutfitScorer::shoe('giayslingback');
        $this->assertSame(['giayslingback', 'slingback'], $slingback['exact']);
        $plain = $scorer->table($slingback);
        $this->assertSame(-3, $plain['aokhoac'][0]);
        $this->assertSame(1, $plain['quanjean'][0]);
        $this->assertSame(-3, $plain['vaybody'][0]);
        $this->assertSame(OutfitScorer::FORBIDDEN, $plain['tatcao'][0]);
        $this->assertArrayNotHasKey('aolen', $plain);
        $this->assertSame(1, $scorer->table($slingback, 'sexy')['vaybody'][0]);

        // Mule có gót: nhận luật "tránh" của cao gót (không nhận best của cao gót); cao gót thì không có @got
        $this->assertSame('giaymule@got', OutfitScorer::shoe('giaymule', true)['key']);
        $this->assertSame('giaycaogot', OutfitScorer::shoe('giaycaogot', true)['key']);
        $heel = $scorer->table(OutfitScorer::shoe('giaymule', true));
        $this->assertSame(-3, $heel['vaybody'][0]);
        $this->assertSame(1, $heel['aokhoac'][0]);
        $this->assertArrayNotHasKey('vaybody', $scorer->table(OutfitScorer::shoe('giaymule')));

        $this->assertSame([-2, 'quanjean+1, aokhoac-3'], OutfitScorer::score(['aokhoac', 'quanjean', 'thudong'], $plain));
    }

    public function test_ranked_gu_ranks_dip_blocks_and_forbidden_dropped(): void
    {
        $this->rule('giaymule', 'vaybody', 'best', context: 'sexy');
        $this->rule('giaymule', 'quanshort', 'good', context: 'sexy');
        $this->rule(null, 'vaybody', 'avoid', context: 'dilam');
        $this->rule(null, 'chanvaymini', 'best', context: 'dilam');
        $this->rule(null, 'blazer', 'best', context: 'dilam');
        $this->rule('giaymule', 'tatcao', 'avoid', source: 'user', confirmed: true);

        $body = $this->outfit(['vaybody', 'sexy']);              // gu +2, dịp đi làm -3 -> xếp sau
        $short = $this->outfit(['quanshort', 'sexy']);           // gu +1
        $mini = $this->outfit(['chanvaymini', 'blazer', 'sexy']); // gu 0, dịp +4 (bậc 1)
        $plain = $this->outfit(['aothun', 'sexy']);              // 0 / 0
        $banned = $this->outfit(['vaybody', 'tatcao', 'sexy']);  // cấm
        $this->outfit(['vaybody', 'sexy'], cover: false);        // không ảnh gốc
        $skip = $this->outfit(['vaybody', 'sexy', 'claudetao']);

        // Chỉ gu: vaybody (+2) và quanshort (+1) cùng bậc 0 với 0 -> giữ id; outfit cấm bị bỏ
        $data = $this->api('ranked', ['shoe' => 'giaymule', 'gu' => 'sexy', 'skip_tags' => 'claudetao'])->json('data');
        $this->assertSame([$body->id, $short->id, $mini->id, $plain->id], array_column($data, 'id'));
        $this->assertSame([2, 'vaybody+2'], [$data[0]['score_gu'], $data[0]['hits_gu']]);

        // Gu + dịp đi làm: vaybody âm ở dịp -> xuống cuối; cùng bậc gu thì dịp cao trước (mini)
        $data = $this->api('ranked', ['shoe' => 'giaymule', 'gu' => 'sexy', 'dip' => 'dilam', 'skip_tags' => 'claudetao'])->json('data');
        $this->assertSame([$mini->id, $short->id, $plain->id, $body->id], array_column($data, 'id'));
        $this->assertSame(-3, $data[3]['score_dip']);

        // recent xếp sau; exclude bỏ; must_tag; limit cắt tới hết hạng
        $data = $this->api('ranked', ['shoe' => 'giaymule', 'gu' => 'sexy', 'recent' => "{$body->id}", 'exclude' => "{$plain->id},{$skip->id}"])->json('data');
        $this->assertSame([$short->id, $mini->id, $body->id], array_column($data, 'id'));
        $this->assertTrue($data[2]['recent']);
        $data = $this->api('ranked', ['shoe' => 'giaymule', 'gu' => 'sexy', 'skip_tags' => 'claudetao', 'limit' => 1])->json('data');
        $this->assertSame([$body->id, $short->id, $mini->id, $plain->id], array_column($data, 'id')); // cùng 1 hạng
        $this->assertSame([$mini->id], array_column($this->api('ranked', ['shoe' => 'giaymule', 'must_tag' => 'chanvaymini'])->json('data'), 'id'));

        // prefer_first (lô theo gu) trước điểm; mùa
        $winter = $this->outfit(['aothun', 'thudong']);
        $data = $this->api('ranked', ['shoe' => 'giaymule', 'prefer_first' => 'thudong', 'season' => 'thudong,xuanthu'])->json('data');
        $this->assertSame($winter->id, $data[0]['id']);
    }

    public function test_scores_follow_outfit_and_rule_changes(): void
    {
        $this->rule('giaymule', 'aokhoac', 'best');
        $outfit = $this->outfit(['aothun']);
        $this->api('summary', ['shoe' => 'giaymule', 'tags' => 'aothun'])->assertJsonPath('data.0.phoi_duoc', 0);
        $this->assertSame(1, DB::table('outfit_score_versions')->count());

        // Sửa hashtag: outfit được tính lại ngay (không tính lại cả khoá)
        $built = DB::table('outfit_score_versions')->value('built_at');
        $outfit->syncHashtags(['aothun', 'aokhoac']);
        $this->assertSame(2, (int) DB::table('outfit_shoe_scores')->where('outfit_id', $outfit->id)->where('context', '')->value('score'));
        $this->api('summary', ['shoe' => 'giaymule', 'tags' => 'aothun'])->assertJsonPath('data.0.phoi_duoc', 1);
        $this->assertSame($built, DB::table('outfit_score_versions')->value('built_at'));

        // Đổi luật: điểm cũ -> lần hỏi sau tự tính lại
        StylingRule::query()->update(['relation' => 'avoid']);
        $this->api('summary', ['shoe' => 'giaymule', 'tags' => 'aothun'])->assertJsonPath('data.0.phoi_duoc', 0);
        $this->assertSame(-3, (int) DB::table('outfit_shoe_scores')->where('outfit_id', $outfit->id)->value('score'));

        // Xoá outfit: dòng điểm đi theo
        $outfit->delete();
        $this->assertSame(0, DB::table('outfit_shoe_scores')->count());

        // Loại giày lạ
        $this->withToken($this->user->issueApiToken())->getJson('/api/outfit-scores/summary?shoe=giaylalam&tags=a')->assertStatus(422);
    }

    public function test_summary_counts_per_label_like_kehoach(): void
    {
        $this->rule('giaymule', 'vaybody', 'best', context: 'sexy');
        $this->rule(null, 'quanjean', 'best');
        $this->rule('giaymule', 'aomangto', 'avoid', source: 'user', confirmed: true);
        $this->outfit(['vaybody', 'sexy']);              // sexy: +2
        $this->outfit(['aothun', 'sexy']);               // sexy: 0
        $this->outfit(['quanjean', 'dilam']);            // chung +2 -> dilam phối được
        $this->outfit(['quanjean', 'aomangto', 'dilam']); // vi phạm luật cấm -> không tính
        $this->outfit(['vaybody', 'sexy'], cover: false);

        $data = collect($this->api('summary', ['shoe' => 'giaymule', 'tags' => 'sexy,dilam,henho'])->json('data'))->keyBy('tag');
        $this->assertSame(['tag' => 'sexy', 'tong' => 2, 'phoi_duoc' => 1], $data['sexy']);
        $this->assertSame(['tag' => 'dilam', 'tong' => 1, 'phoi_duoc' => 1], $data['dilam']);
        $this->assertSame(0, $data['henho']['tong']);
    }

    public function test_page_lists_outfits_by_shoe_score(): void
    {
        $this->rule('giaymule', 'vaybody', 'best', context: 'sexy');
        $this->rule(null, 'vaybody', 'avoid', context: 'dilam');
        $this->rule('giaymule', 'tatcao', 'avoid', source: 'user', confirmed: true);
        $this->outfit(['vaybody', 'sexy']);
        $this->outfit(['aothun', 'sexy']);
        $this->outfit(['vaybody', 'tatcao']);
        $other = User::factory()->create()->outfits()->create(['title' => 'Outfit người khác', 'items' => '- a']);

        $this->actingAs($this->user)->get('/shoe-scores?shoe=giaymule&gu=sexy&dip=dilam')->assertOk()
            ->assertSee('Điểm outfit theo loại giày')->assertSee('vaybody +2')->assertSee('dilam -3')
            ->assertSee('1 phối được')->assertDontSee('Outfit người khác')->assertDontSee('vaybody tatcao');
        $this->get('/shoe-scores?shoe=giaymule&cam=1')->assertOk()->assertSee('tatcao cấm')->assertSee('1 bị cấm');
        $this->get('/shoe-scores')->assertOk()->assertSee('giaycaogot'); // mặc định loại giày đầu danh sách
        $this->get('/shoe-scores?shoe=giaylalam')->assertSessionHasErrors('shoe');
    }
}
