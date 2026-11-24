<?php

namespace Tests\Feature\Brand;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\Product;
use App\Models\Profile;
use App\Models\User;
use App\Services\BrandInsightsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Marcas verificadas: sello, página, patrocinio solo entre lo apto y estadísticas anónimas. */
class BrandProgramTest extends TestCase
{
    use RefreshDatabase;

    private function ingredient(string $name): Ingredient
    {
        $ingredient = new Ingredient();
        $ingredient->name = $name;
        $ingredient->save();

        return $ingredient;
    }

    private function product(string $name, Brand $brand, Category $category, array $ingredients): Product
    {
        $product = Product::create(['name' => $name, 'barcode' => (string) random_int(1000000000000, 9999999999999), 'brand_id' => $brand->id, 'category_id' => $category->id, 'origin' => 'Argentina']);
        $product->ingredients()->attach(collect($ingredients)->mapWithKeys(fn ($i) => [$i->id => ['is_trace' => false]])->all());

        return $product;
    }

    private function household(array $ingredientIds): User
    {
        $user = User::factory()->create();
        Profile::factory()->forOwner($user)->create()->ingredients()->sync($ingredientIds);

        return $user;
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $roleId = DB::table('roles')->where('name', 'admin')->value('id') ?? DB::table('roles')->insertGetId(['name' => 'admin']);
        DB::table('role_user')->insert(['user_id' => $admin->id, 'role_id' => $roleId]);

        return $admin;
    }

    public function test_el_patrocinado_va_primero_solo_si_es_apto_y_la_marca_esta_verificada(): void
    {
        $category = Category::create(['name' => 'GALLETITAS Y BIZCOCHOS']);
        $trigo = $this->ingredient('harina de trigo');
        $arroz = $this->ingredient('harina de arroz');
        $comun = Brand::create(['name' => 'Común']);
        $patrocinaApto = Brand::create(['name' => 'Patrocina', 'verified_at' => now(), 'sponsored_until' => now()->addMonth()]);
        $patrocinaNoApto = Brand::create(['name' => 'Patrocina con trigo', 'verified_at' => now(), 'sponsored_until' => now()->addMonth()]);
        $sinVerificar = Brand::create(['name' => 'Sin verificar', 'sponsored_until' => now()->addMonth()]);
        $base = $this->product('Base', $comun, $category, [$trigo]);
        for ($i = 0; $i < 3; $i++) {
            DB::table('scans_history')->insert(['user_id' => User::factory()->create()->id, 'product_id' => $this->product("Popular $i", $comun, $category, [$arroz])->id, 'scanned_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->product('Patrocinado con trigo', $patrocinaNoApto, $category, [$trigo]);
        $this->product('Pretende patrocinar', $sinVerificar, $category, [$arroz]);
        $this->product('Patrocinado apto', $patrocinaApto, $category, [$arroz]);
        $this->product('Otro de la marca', $patrocinaApto, $category, [$arroz]);
        $celiaco = $this->household([$trigo->id]);

        $products = $this->actingAs($celiaco)->getJson("/api/products/{$base->id}/alternatives")->assertOk()->json('products');

        $this->assertSame('Patrocinado apto', $products[0]['name']);
        $this->assertTrue($products[0]['sponsored']);
        $this->assertTrue($products[0]['brand']['sponsored']);
        $this->assertNotContains('Patrocinado con trigo', array_column($products, 'name'));
        $this->assertFalse(collect($products)->firstWhere('name', 'Pretende patrocinar')['brand']['sponsored']);
        // La etiqueta va en un solo producto, aunque la marca tenga otros en la lista.
        $this->assertSame(1, collect($products)->where('sponsored', true)->count());
        $this->assertArrayNotHasKey('contact_email', $products[0]['brand']);

        $page = $this->actingAs($celiaco)->getJson("/api/categories/{$category->id}/safe-products")->assertOk()->json('products');
        $this->assertSame('Patrocinado apto', $page[0]['name']);
    }

    public function test_la_pagina_de_la_marca_muestra_lo_declarado_solo_si_esta_verificada(): void
    {
        $category = Category::create(['name' => 'CAFÉ']);
        $verificada = Brand::create(['name' => 'Verificada', 'verified_at' => now(), 'allergen_policy' => 'Planta libre de gluten', 'contact_email' => 'interno@marca.test']);
        $comun = Brand::create(['name' => 'Común', 'allergen_policy' => 'No verificado']);
        $this->product('Café', $verificada, $category, [$this->ingredient('café')]);
        $user = User::factory()->create();

        $this->actingAs($user)->getJson("/api/brands/{$verificada->id}/page")->assertOk()
            ->assertJsonPath('brand.verified', true)
            ->assertJsonPath('brand.allergen_policy', 'Planta libre de gluten')
            ->assertJsonMissingPath('brand.contact_email')
            ->assertJsonPath('products.0.name', 'Café')
            ->assertJsonPath('total', 1);
        $this->actingAs($user)->getJson("/api/brands/{$comun->id}/page")->assertOk()
            ->assertJsonPath('brand.verified', false)
            ->assertJsonMissingPath('brand.allergen_policy');
    }

    public function test_el_panel_verifica_y_solo_una_verificada_patrocina(): void
    {
        $brand = Brand::create(['name' => 'Marca']);
        $admin = $this->admin();

        $this->actingAs($admin)->post("/brand-program/{$brand->id}", ['sponsored_until' => now()->addMonth()->format('Y-m-d')])->assertSessionHasErrors('sponsored_until');
        $this->actingAs($admin)->post("/brand-program/{$brand->id}", ['verified' => 1, 'sponsored_until' => now()->addMonth()->format('Y-m-d'), 'website' => 'https://marca.test'])->assertRedirect();
        $first = $brand->fresh()->verified_at;
        $this->assertTrue($brand->fresh()->sponsored);

        $this->travel(2)->days();
        $this->actingAs($admin)->post("/brand-program/{$brand->id}", ['verified' => 1])->assertRedirect();
        $this->assertEquals($first, $brand->fresh()->verified_at);
        $this->assertFalse($brand->fresh()->sponsored);

        $this->actingAs($admin)->get('/brand-program?filtro=verificadas')->assertOk()->assertSee('Marca');
        $this->actingAs(User::factory()->create())->get('/brand-program')->assertRedirect();
    }

    public function test_las_estadisticas_son_anonimas_y_esconden_restricciones_con_pocos_hogares(): void
    {
        $category = Category::create(['name' => 'CAFÉ']);
        $brand = Brand::create(['name' => 'Marca', 'verified_at' => now()]);
        $gluten = $this->ingredient('Gluten');
        $product = $this->product('Café', $brand, $category, [$this->ingredient('café')]);
        $scan = function (User $user) use ($product) {
            $id = DB::table('scans_history')->insertGetId(['user_id' => $user->id, 'product_id' => $product->id, 'scanned_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $profileId = Profile::where('owner_id', $user->id)->value('id');
            DB::table('scan_history_results')->insert(['scan_history_id' => $id, 'scanned_at' => now(), 'profile_name' => 'x', 'result' => 0, 'profile_id' => $profileId, 'unsafe_ingredients' => '[]']);
        };
        for ($i = 0; $i < BrandInsightsService::MIN_HOUSEHOLDS - 1; $i++) {
            $scan($this->household([$gluten->id]));
        }

        $stats = app(BrandInsightsService::class)->for($brand, 90);
        $this->assertSame(BrandInsightsService::MIN_HOUSEHOLDS - 1, $stats['households']);
        $this->assertNull($stats['restrictions']);
        $this->assertSame(0, $stats['unsafe_percent']);

        $scan($this->household([]));
        $stats = app(BrandInsightsService::class)->for($brand, 90);
        $this->assertSame([['name' => 'Gluten', 'percent' => 90]], $stats['restrictions']->all());

        $this->actingAs($this->admin())->get("/brand-program/{$brand->id}")->assertOk()->assertSee('Gluten: 90 %');
    }
}
