<?php

namespace Tests\Feature\Profile;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\Product;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Ocultar un perfil: sigue en la familia, pero no cuenta al escanear (y es de cada cuenta). */
class HiddenProfilesTest extends TestCase
{
    use RefreshDatabase;

    private function ingredient(string $name): Ingredient
    {
        $ingredient = new Ingredient();
        $ingredient->name = $name;
        $ingredient->save();

        return $ingredient;
    }

    public function test_un_perfil_oculto_no_cuenta_en_el_veredicto_ni_en_las_listas(): void
    {
        $ana = User::factory()->create();
        $main = Profile::factory()->forOwner($ana)->create(['is_main' => true]);
        $nene = Profile::factory()->forOwner($ana)->create(['name' => 'Nene']);
        $trigo = $this->ingredient('harina de trigo');
        $nene->ingredients()->sync([$trigo->id]);
        $category = Category::create(['name' => 'GALLETITAS Y BIZCOCHOS']);
        $brand = Brand::create(['name' => 'Marca']);
        $galletitas = Product::create(['name' => 'Galletitas', 'barcode' => '7790000000017', 'brand_id' => $brand->id, 'category_id' => $category->id, 'origin' => 'Argentina']);
        $galletitas->ingredients()->attach([$trigo->id => ['is_trace' => false]]);

        $this->assertArrayHasKey($nene->id, $this->actingAs($ana)->getJson("/api/products/{$galletitas->id}")->json('compatibility'));

        $this->actingAs($ana)->putJson("/api/profiles/{$nene->id}/hidden", ['hidden' => true])->assertOk();

        $compatibility = $this->actingAs($ana)->getJson("/api/products/{$galletitas->id}")->json('compatibility');
        $this->assertArrayNotHasKey($nene->id, $compatibility);
        $this->assertArrayHasKey($main->id, $compatibility);
        $listed = collect($this->actingAs($ana)->getJson('/api/user-profiles')->json());
        $this->assertTrue($listed->firstWhere('id', $nene->id)['hidden']);
        $this->assertFalse($listed->firstWhere('id', $main->id)['hidden']);
        // Sin el perfil que evita el trigo, las galletitas ya aparecen entre los aptos de la categoría.
        $this->assertSame(['Galletitas'], array_column($this->actingAs($ana)->getJson("/api/categories/{$category->id}/safe-products")->json('products'), 'name'));

        $this->actingAs($ana)->putJson("/api/profiles/{$nene->id}/hidden", ['hidden' => false])->assertOk();
        $this->assertArrayHasKey($nene->id, $this->actingAs($ana)->getJson("/api/products/{$galletitas->id}")->json('compatibility'));
    }

    public function test_ocultar_es_de_cada_cuenta_y_solo_perfiles_que_se_ven(): void
    {
        $ana = User::factory()->create();
        $leo = User::factory()->create();
        $perfilDeLeo = Profile::factory()->forOwner($leo)->create(['is_main' => true]);
        $perfilDeLeo->sharedUsers()->attach($ana->id, ['can_edit' => false]);
        $ajeno = Profile::factory()->forOwner(User::factory()->create())->create();

        $this->actingAs($ana)->putJson("/api/profiles/{$perfilDeLeo->id}/hidden", ['hidden' => true])->assertOk();
        $this->actingAs($ana)->putJson("/api/profiles/{$ajeno->id}/hidden", ['hidden' => true])->assertNotFound();

        $this->assertTrue(collect($this->actingAs($ana)->getJson('/api/user-profiles')->json())->firstWhere('id', $perfilDeLeo->id)['hidden']);
        $this->assertFalse(collect($this->actingAs($leo)->getJson('/api/user-profiles')->json())->firstWhere('id', $perfilDeLeo->id)['hidden']);
    }
}
