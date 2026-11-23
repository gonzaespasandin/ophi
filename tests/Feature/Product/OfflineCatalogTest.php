<?php

namespace Tests\Feature\Product;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** El catálogo compacto para escanear sin conexión. */
class OfflineCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('plans')->insert([
            ['id' => 1, 'name' => 'free', 'price_per_month' => 0, 'price_per_year' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'premium', 'price_per_month' => 4999, 'price_per_year' => 59988, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function user(bool $premium): User
    {
        $user = User::factory()->create();
        Subscription::create(['user_id' => $user->id, 'plan_id' => $premium ? 2 : 1, 'subscription_end_timestamp' => now()->addMonth()]);

        return $user;
    }

    public function test_trae_los_productos_con_codigo_y_sus_ingredientes_con_padres(): void
    {
        $brand = Brand::create(['name' => 'Dulce Casa']);
        $category = Category::create(['name' => 'Golosinas']);
        $gluten = new Ingredient(); $gluten->name = 'gluten'; $gluten->save();
        $trigo = new Ingredient(); $trigo->name = 'harina de trigo'; $trigo->save();
        $mani = new Ingredient(); $mani->name = 'maní'; $mani->save();
        DB::table('ingredient_ingredient')->insert(['parent_id' => $gluten->id, 'child_id' => $trigo->id]);
        $alfajor = Product::create(['name' => 'Alfajor', 'barcode' => '7791234567897', 'brand_id' => $brand->id, 'category_id' => $category->id, 'origin' => 'Argentina']);
        $alfajor->ingredients()->attach([$trigo->id => ['is_trace' => false], $mani->id => ['is_trace' => true]]);
        Product::create(['name' => 'Sin código', 'brand_id' => $brand->id, 'category_id' => $category->id, 'origin' => 'Argentina']);

        $response = $this->actingAs($this->user(premium: true))->getJson('/api/offline/catalog')->assertOk();

        $this->assertCount(1, $response->json('products'));
        $this->assertSame([$alfajor->id, '7791234567897', 'Alfajor', 'Dulce Casa', [[$trigo->id, 0], [$mani->id, 1]]], $response->json('products.0'));
        $this->assertSame(['harina de trigo', [$gluten->id]], $response->json("ingredients.{$trigo->id}"));
        $this->assertNotNull($response->json('generated_at'));
    }

    public function test_es_de_premium(): void
    {
        $this->actingAs($this->user(premium: false))->getJson('/api/offline/catalog')->assertForbidden();
    }
}
