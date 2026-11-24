<?php

namespace Tests\Feature\Product;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\Product;
use App\Models\Profile;
use App\Models\User;
use App\Services\CategoryBrowseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Alternativas aptas de la misma categoría y el recorrido por categorías. */
class SafeAlternativesTest extends TestCase
{
    use RefreshDatabase;

    private Brand $brand;

    protected function setUp(): void
    {
        parent::setUp();
        $this->brand = Brand::create(['name' => 'Marca']);
    }

    private function ingredient(string $name): Ingredient
    {
        $ingredient = new Ingredient();
        $ingredient->name = $name;
        $ingredient->save();

        return $ingredient;
    }

    /** @param array<int, Ingredient> $ingredients */
    private function product(string $name, Category $category, array $ingredients): Product
    {
        $product = Product::create(['name' => $name, 'barcode' => (string) random_int(1000000000000, 9999999999999), 'brand_id' => $this->brand->id, 'category_id' => $category->id, 'origin' => 'Argentina']);
        $product->ingredients()->attach(collect($ingredients)->mapWithKeys(fn ($i) => [$i->id => ['is_trace' => false]])->all());

        return $product;
    }

    private function household(array $ingredientIds, array $terms = []): User
    {
        $user = User::factory()->create();
        $profile = Profile::factory()->forOwner($user)->create(['custom_terms' => $terms]);
        $profile->ingredients()->sync($ingredientIds);

        return $user;
    }

    public function test_las_alternativas_son_de_la_misma_categoria_aptas_y_con_ingredientes(): void
    {
        $galletitas = Category::create(['name' => 'GALLETITAS Y BIZCOCHOS']);
        $otra = Category::create(['name' => 'CAFÉ']);
        $trigo = $this->ingredient('harina de trigo');
        $arroz = $this->ingredient('harina de arroz');
        $sesamo = $this->ingredient('semillas de sésamo');
        $conTrigo = $this->product('Con trigo', $galletitas, [$trigo]);
        $deArroz = $this->product('De arroz', $galletitas, [$arroz]);
        $this->product('Con sésamo', $galletitas, [$arroz, $sesamo]);
        $this->product('Sin ingredientes', $galletitas, []);
        $this->product('Otra categoría', $otra, [$arroz]);
        $user = $this->household([$trigo->id], ['sesamo']);

        $response = $this->actingAs($user)->getJson("/api/products/{$conTrigo->id}/alternatives")->assertOk();

        $this->assertSame(['De arroz'], array_column($response->json('products'), 'name'));
        $this->assertSame(['id' => $galletitas->id, 'name' => 'Galletitas y bizcochos'], $response->json('category'));
        $this->assertSame($deArroz->id, $response->json('products.0.id'));
    }

    public function test_primero_las_mas_escaneadas(): void
    {
        $category = Category::create(['name' => 'CAFÉ']);
        $cafe = $this->ingredient('café');
        $poco = $this->product('Poco escaneado', $category, [$cafe]);
        $mucho = $this->product('Muy escaneado', $category, [$cafe]);
        $user = $this->household([]);
        foreach ([$mucho, $mucho, $poco] as $product) {
            DB::table('scans_history')->insert(['user_id' => $user->id, 'product_id' => $product->id, 'scanned_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }

        $response = $this->actingAs($user)->getJson("/api/categories/{$category->id}/safe-products")->assertOk();

        $this->assertSame(['Muy escaneado', 'Poco escaneado'], array_column($response->json('products'), 'name'));
        $this->assertNull($response->json('next_page'));
    }

    public function test_la_categoria_se_recorre_por_paginas(): void
    {
        $category = Category::create(['name' => 'CAFÉ']);
        $cafe = $this->ingredient('café');
        for ($i = 0; $i < 21; $i++) {
            $this->product("Café $i", $category, [$cafe]);
        }
        $user = $this->household([]);

        $first = $this->actingAs($user)->getJson("/api/categories/{$category->id}/safe-products")->assertOk();
        $second = $this->actingAs($user)->getJson("/api/categories/{$category->id}/safe-products?page=2")->assertOk();

        $this->assertCount(20, $first->json('products'));
        $this->assertSame(2, $first->json('next_page'));
        $this->assertCount(1, $second->json('products'));
    }

    public function test_para_explorar_solo_las_oficiales_de_consumo_con_productos_suficientes(): void
    {
        $cafe = $this->ingredient('café');
        $oficial = Category::create(['name' => 'CONFITURAS ( COMPOTAS; DULCES )']);
        $industrial = Category::create(['name' => 'ADITIVOS AROMATIZANTES']);
        $importada = Category::create(['name' => 'Alimentos de origen vegetal, Untables']);
        $chica = Category::create(['name' => 'CALDOS']);
        foreach ([$oficial, $industrial, $importada] as $category) {
            for ($i = 0; $i < CategoryBrowseService::MIN_PRODUCTS; $i++) {
                $this->product("P $i", $category, [$cafe]);
            }
        }
        $this->product('Uno solo', $chica, [$cafe]);

        $response = $this->actingAs($this->household([]))->getJson('/api/categories/browse')->assertOk();

        $this->assertSame([['id' => $oficial->id, 'name' => 'Confituras', 'products' => CategoryBrowseService::MIN_PRODUCTS]], $response->json());
    }
}
