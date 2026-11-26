<?php

namespace Tests\Feature\Groups;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Notification;
use App\Models\Product;
use App\Models\Profile;
use App\Models\User;
use App\Services\GroupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** "Mirá esto" entre cuentas y "Estoy en el súper" al Hogar. */
class LookShareTest extends TestCase
{
    use RefreshDatabase;

    private function linked(User $owner, string $name, bool $home = true): User
    {
        $user = User::factory()->create(['name' => $name]);
        $profile = Profile::factory()->forOwner($user)->create(['is_main' => true, 'name' => $name]);
        DB::table('profile_user')->insert(['profile_id' => $profile->id, 'user_id' => $owner->id, 'can_edit' => false]);
        if ($home) {
            app(GroupService::class)->addToHome($owner, $profile->id);
        }

        return $user;
    }

    private function product(): Product
    {
        $brand = Brand::create(['name' => 'Marca']);
        $category = Category::create(['name' => 'GALLETITAS']);

        return Product::create(['name' => 'Galletitas', 'barcode' => '7790000000017', 'brand_id' => $brand->id, 'category_id' => $category->id, 'origin' => 'Argentina']);
    }

    private function inbox(User $user, string $kind)
    {
        return Notification::where('kind', $kind)->whereHas('users', fn ($q) => $q->where('users.id', $user->id))->get();
    }

    public function test_mira_esto_llega_con_precio_y_frase_y_se_contesta(): void
    {
        $gon = User::factory()->create(['name' => 'Gon']);
        $lu = $this->linked($gon, 'Lu');
        $product = $this->product();

        $this->actingAs($gon)->postJson('/api/looks', ['product_id' => $product->id, 'recipient_ids' => [$lu->id], 'price' => 1234.5, 'phrase' => 'buy_one'])
            ->assertOk()->assertJson(['sent' => 1]);

        $look = $this->inbox($lu, 'look_this')->first();
        $this->assertSame('Gon: ¿Te compro uno?', $look->title);
        $this->assertSame('Galletitas · Marca · $1.234,50', $look->body);
        $this->assertSame($product->id, $look->product_id);

        $this->actingAs($lu)->postJson("/api/looks/{$look->id}/reaction", ['reaction' => 'yes'])->assertOk();
        $reaction = $this->inbox($gon, 'look_reaction')->first();
        $this->assertSame('Lu: ¡Sí, dale!', $reaction->title);
        $this->assertSame('Sobre Galletitas. Lo sumamos a tu lista de compras.', $reaction->body);
        // Un sí: va a la lista de compras de quien lo mandó.
        $this->assertTrue(\App\Models\ShoppingListItem::where('owner_id', $gon->id)->where('product_id', $product->id)->exists());
        // Una sola respuesta.
        $this->actingAs($lu)->postJson("/api/looks/{$look->id}/reaction", ['reaction' => 'no'])->assertStatus(422);
        // Solo quien lo recibió contesta.
        $this->actingAs($gon)->postJson("/api/looks/{$look->id}/reaction", ['reaction' => 'no'])->assertNotFound();
    }

    public function test_una_respuesta_negativa_no_toca_la_lista(): void
    {
        $gon = User::factory()->create(['name' => 'Gon']);
        $lu = $this->linked($gon, 'Lu');
        $product = $this->product();
        $this->actingAs($gon)->postJson('/api/looks', ['product_id' => $product->id, 'recipient_ids' => [$lu->id]])->assertOk();
        $look = $this->inbox($lu, 'look_this')->first();

        $this->actingAs($lu)->postJson("/api/looks/{$look->id}/reaction", ['reaction' => 'have'])->assertOk();

        $this->assertFalse(\App\Models\ShoppingListItem::where('owner_id', $gon->id)->exists());
        $this->assertSame('Sobre Galletitas.', $this->inbox($gon, 'look_reaction')->first()->body);
    }

    public function test_solo_a_cuentas_que_tiene_agregadas(): void
    {
        $gon = User::factory()->create();
        $ajena = User::factory()->create();

        $this->actingAs($gon)->postJson('/api/looks', ['product_id' => $this->product()->id, 'recipient_ids' => [$ajena->id]])->assertStatus(422);
    }

    public function test_estoy_en_el_super_avisa_solo_al_hogar_y_no_se_repite_enseguida(): void
    {
        $gon = User::factory()->create(['name' => 'Gon']);
        $lu = $this->linked($gon, 'Lu');
        $amigo = $this->linked($gon, 'Amigo', home: false);

        $this->actingAs($gon)->postJson('/api/household/at-store')->assertOk()->assertJson(['sent' => 1]);
        $this->assertSame('Gon está en el súper', $this->inbox($lu, 'at_store')->first()->title);
        $this->assertCount(0, $this->inbox($amigo, 'at_store'));

        $this->actingAs($gon)->postJson('/api/household/at-store')->assertStatus(422);
        $this->travel(31)->minutes();
        $this->actingAs($gon)->postJson('/api/household/at-store')->assertOk();
    }
}
