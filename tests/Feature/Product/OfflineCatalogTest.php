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

    private function scan(Product $product, int $times, int $daysAgo = 1): void
    {
        $user = User::factory()->create();
        for ($i = 0; $i < $times; $i++) {
            DB::table('scans_history')->insert(['user_id' => $user->id, 'product_id' => $product->id, 'scanned_at' => now()->subDays($daysAgo), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function product(string $name, ?string $barcode, Brand $brand, Category $category): Product
    {
        return Product::create(['name' => $name, 'barcode' => $barcode, 'brand_id' => $brand->id, 'category_id' => $category->id, 'origin' => 'Argentina']);
    }

    public function test_trae_los_mas_escaneados_de_los_ultimos_90_dias_con_sus_ingredientes(): void
    {
        $brand = Brand::create(['name' => 'Dulce Casa']);
        $category = Category::create(['name' => 'Golosinas']);
        $gluten = new Ingredient(); $gluten->name = 'gluten'; $gluten->save();
        $trigo = new Ingredient(); $trigo->name = 'harina de trigo'; $trigo->save();
        $mani = new Ingredient(); $mani->name = 'maní'; $mani->save();
        DB::table('ingredient_ingredient')->insert(['parent_id' => $gluten->id, 'child_id' => $trigo->id]);
        $alfajor = $this->product('Alfajor', '7791234567897', $brand, $category);
        $alfajor->ingredients()->attach([$trigo->id => ['is_trace' => false], $mani->id => ['is_trace' => true]]);
        $galletitas = $this->product('Galletitas', '7790000000017', $brand, $category);
        $viejo = $this->product('Escaneado hace mucho', '7790000000024', $brand, $category);
        $sinCodigo = $this->product('Sin código', null, $brand, $category);
        $this->product('Nunca escaneado', '7790000000031', $brand, $category);
        $this->scan($galletitas, 1);
        $this->scan($alfajor, 3);
        $this->scan($viejo, 5, daysAgo: 100);
        $this->scan($sinCodigo, 5);

        $response = $this->actingAs($this->user(premium: true))->getJson('/api/offline/catalog')->assertOk();

        $this->assertSame(['Alfajor', 'Galletitas'], array_column($response->json('products'), 2));
        $this->assertSame([$alfajor->id, '7791234567897', 'Alfajor', 'Dulce Casa', [[$trigo->id, 0], [$mani->id, 1]]], $response->json('products.0'));
        $this->assertSame(['harina de trigo', [$gluten->id]], $response->json("ingredients.{$trigo->id}"));
        $this->assertNotNull($response->json('generated_at'));
    }

    public function test_son_como_mucho_30(): void
    {
        $brand = Brand::create(['name' => 'Marca']);
        $category = Category::create(['name' => 'Varios']);
        for ($i = 1; $i <= 32; $i++) {
            $this->scan($this->product("Producto $i", sprintf('779%010d', $i), $brand, $category), 1);
        }

        $response = $this->actingAs($this->user(premium: true))->getJson('/api/offline/catalog')->assertOk();

        $this->assertCount(30, $response->json('products'));
    }

    public function test_es_de_premium(): void
    {
        $this->actingAs($this->user(premium: false))->getJson('/api/offline/catalog')->assertForbidden();
    }
}
