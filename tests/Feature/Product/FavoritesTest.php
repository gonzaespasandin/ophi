<?php

namespace Tests\Feature\Product;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\Product;
use App\Models\User;
use App\Services\ProductIngredientSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Favoritos y el aviso cuando cambian los ingredientes de uno. */
class FavoritesTest extends TestCase
{
    use RefreshDatabase;

    private function product(): Product
    {
        $brand = Brand::create(['name' => 'Marca']);
        $category = Category::create(['name' => 'Galletitas']);
        $product = Product::create(['name' => 'Galletitas de agua', 'barcode' => '7790000000017', 'brand_id' => $brand->id, 'category_id' => $category->id, 'origin' => 'Argentina']);
        foreach (['harina de arroz', 'aceite'] as $name) {
            $ingredient = new Ingredient();
            $ingredient->name = $name;
            $ingredient->save();
            $product->ingredients()->attach($ingredient->id, ['is_trace' => false]);
        }

        return $product;
    }

    public function test_guardar_listar_y_quitar_un_favorito(): void
    {
        $user = User::factory()->create();
        $product = $this->product();

        $this->actingAs($user)->postJson("/api/favorites/{$product->id}")->assertOk()->assertJsonPath('is_favorite', true);
        $this->actingAs($user)->postJson("/api/favorites/{$product->id}")->assertOk();
        $this->actingAs($user)->getJson('/api/favorites')->assertJsonCount(1)->assertJsonPath('0.id', $product->id);
        $this->actingAs($user)->postJson('/api/scanner/process', ['codigo' => $product->barcode])->assertJsonPath('is_favorite', true);

        $this->actingAs($user)->deleteJson("/api/favorites/{$product->id}")->assertOk();
        $this->actingAs($user)->getJson('/api/favorites')->assertJsonCount(0);
        $this->actingAs($user)->postJson('/api/scanner/process', ['codigo' => $product->barcode])->assertJsonPath('is_favorite', false);
    }

    public function test_si_cambian_los_ingredientes_avisa_una_vez_a_quien_lo_tiene_guardado(): void
    {
        $fan = User::factory()->create();
        $other = User::factory()->create();
        $product = $this->product();
        $this->actingAs($fan)->postJson("/api/favorites/{$product->id}")->assertOk();
        $sync = app(ProductIngredientSyncService::class);

        // Los mismos ingredientes no avisan.
        $sync->sync($product, [['nombre' => 'harina de arroz', 'is_trace' => false], ['nombre' => 'aceite', 'is_trace' => false]]);
        $this->actingAs($fan)->getJson('/api/notifications')->assertJsonCount(0);

        // Una traza nueva sí.
        $sync->sync($product, [['nombre' => 'harina de arroz', 'is_trace' => false], ['nombre' => 'aceite', 'is_trace' => false], ['nombre' => 'maní', 'is_trace' => true]]);
        $this->actingAs($fan)->getJson('/api/notifications')
            ->assertJsonCount(1)
            ->assertJsonPath('0.kind', 'ingredients_changed')
            ->assertJsonPath('0.product.id', $product->id);
        $this->actingAs($other)->getJson('/api/notifications')->assertJsonCount(0);

        // Repetir la misma lista no vuelve a avisar.
        $sync->sync($product, [['nombre' => 'harina de arroz', 'is_trace' => false], ['nombre' => 'aceite', 'is_trace' => false], ['nombre' => 'maní', 'is_trace' => true]]);
        $this->actingAs($fan)->getJson('/api/notifications')->assertJsonCount(1);
    }
}
