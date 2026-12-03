<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OutfitSearchByIdTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_box_finds_outfit_by_id(): void
    {
        $user = User::factory()->create();
        $a = $user->outfits()->create(['title' => 'Outfit Alpha.', 'items' => '- Áo']);
        $b = $user->outfits()->create(['title' => 'Outfit Beta.', 'items' => '- Áo']);
        $user->outfits()->create(['title' => 'Outfit Gamma.', 'items' => '- Áo']);
        $other = User::factory()->create()->outfits()->create(['title' => 'Outfit Người khác.', 'items' => '- Áo']);

        // Số trơn, "MS<id>", "#id<id>" đều là ID; nhiều ID = outfit có 1 trong các ID
        $this->actingAs($user)->get('/?tags='.$a->id)->assertOk()
            ->assertSee('1 outfit')->assertSee('Outfit Alpha.')->assertDontSee('Outfit Beta.')->assertSee('ID '.$a->id);
        $this->get("/?tags=MS{$a->id} %23id{$b->id}")->assertOk()
            ->assertSee('Outfit Alpha.')->assertSee('Outfit Beta.')->assertDontSee('Outfit Gamma.');

        // ID của tài khoản khác: không thấy
        $this->get('/?tags='.$other->id)->assertOk()->assertDontSee('Outfit Người khác.');
    }
}
