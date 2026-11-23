<?php

namespace Tests\Feature\Submission;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\Product;
use App\Models\ProductSubmission;
use App\Models\Profile;
use App\Models\User;
use App\Services\OcrService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Un usuario escanea un código que ophi no tiene y lo carga con fotos: ve un
 * resultado provisional y un administrador lo aprueba o lo rechaza.
 */
class ProductSubmissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function ingredient(string $name): Ingredient
    {
        $ingredient = new Ingredient();
        $ingredient->name = $name;
        $ingredient->save();

        return $ingredient;
    }

    private function ocrReads(array $items): void
    {
        $this->mock(OcrService::class, fn ($mock) => $mock->shouldReceive('extractIngredientsFromImage')->andReturn($items));
    }

    private function submit(User $user, array $overrides = [])
    {
        return $this->actingAs($user)->post('/api/product-submissions', [
            'barcode' => '7791234567897',
            'name' => 'Alfajor de maicena',
            'brand' => 'Dulce Casa',
            'ingredients_image' => UploadedFile::fake()->image('ingredientes.jpg', 1600, 1200),
            'front_image' => UploadedFile::fake()->image('frente.jpg', 800, 800),
            ...$overrides,
        ], ['Accept' => 'application/json']);
    }

    public function test_la_carga_devuelve_un_resultado_provisional_por_perfil(): void
    {
        $leche = $this->ingredient('leche');
        $mani = $this->ingredient('maní');
        $this->ingredient('azúcar');
        $user = User::factory()->create();
        $lactosa = Profile::factory()->forOwner($user)->create(['name' => 'Ana']);
        $lactosa->ingredients()->attach($leche->id);
        $alergico = Profile::factory()->forOwner($user)->create(['name' => 'Beto']);
        $alergico->ingredients()->attach($mani->id);
        $sinNada = Profile::factory()->forOwner($user)->create(['name' => 'Caro']);

        $this->ocrReads([
            ['nombre' => 'Azúcar', 'ins' => null, 'is_trace' => false],
            ['nombre' => 'Leche', 'ins' => null, 'is_trace' => false],
            ['nombre' => 'Maní', 'ins' => null, 'is_trace' => true],
            ['nombre' => 'Esencia de vainilla', 'ins' => null, 'is_trace' => false],
        ]);

        $response = $this->submit($user)->assertCreated();

        $byProfile = collect($response->json('compatibility'))->keyBy('profile_id');
        $this->assertSame('unsafe', $byProfile[$lactosa->id]['status']);
        $this->assertSame(['leche'], $byProfile[$lactosa->id]['matches']);
        $this->assertSame('warning', $byProfile[$alergico->id]['status']);
        $this->assertSame(['maní'], $byProfile[$alergico->id]['trace_matches']);
        $this->assertSame('safe', $byProfile[$sinNada->id]['status']);
        $this->assertSame(1, $response->json('unknown_count'));
        $this->assertTrue($response->json('ocr_read'));

        $submission = ProductSubmission::first();
        $this->assertSame('pending', $submission->status);
        Storage::disk('local')->assertExists($submission->ingredients_image);
        Storage::disk('local')->assertExists($submission->front_image);
        // El catálogo no cambia hasta que un administrador aprueba.
        $this->assertFalse(Product::where('barcode', '7791234567897')->exists());
        $this->assertSame(3, Ingredient::count());
    }

    public function test_si_el_ocr_falla_la_carga_igual_se_guarda(): void
    {
        $user = User::factory()->create();
        $this->mock(OcrService::class, fn ($mock) => $mock->shouldReceive('extractIngredientsFromImage')->andThrow(new \RuntimeException('OCR caído')));

        $response = $this->submit($user)->assertCreated();

        $this->assertFalse($response->json('ocr_read'));
        $this->assertNull(ProductSubmission::first()->ingredients);
    }

    public function test_no_se_carga_un_codigo_que_ya_existe(): void
    {
        $user = User::factory()->create();
        $brand = Brand::create(['name' => 'Marca']);
        $category = Category::create(['name' => 'Golosinas']);
        Product::create(['name' => 'Alfajor', 'barcode' => '7791234567897', 'brand_id' => $brand->id, 'category_id' => $category->id, 'origin' => 'Argentina']);
        $this->ocrReads([]);

        $this->submit($user)->assertStatus(409);
        $this->assertSame(0, ProductSubmission::count());
    }

    public function test_el_mismo_usuario_no_carga_dos_veces_el_mismo_codigo(): void
    {
        $user = User::factory()->create();
        $this->ocrReads([]);

        $this->submit($user)->assertCreated();
        $this->submit($user)->assertStatus(409);
    }

    public function test_la_foto_de_ingredientes_es_obligatoria(): void
    {
        $user = User::factory()->create();
        $this->ocrReads([]);

        $this->submit($user, ['ingredients_image' => null])->assertUnprocessable()->assertJsonValidationErrors('ingredients_image');
    }

    public function test_el_administrador_aprueba_y_se_crea_el_producto_con_trazas(): void
    {
        $user = User::factory()->create();
        $admin = $this->admin();
        $this->ocrReads([['nombre' => 'Azúcar', 'is_trace' => false]]);
        $this->submit($user)->assertCreated();
        $submission = ProductSubmission::first();

        $this->actingAs($admin)->post("/submissions/{$submission->id}/approve", [
            'name' => 'Alfajor de maicena',
            'brand' => 'Dulce Casa',
            'category' => 'Golosinas',
            'ingredients' => "azúcar\nalmidón de maíz\npuede contener: maní",
        ])->assertRedirect(route('admin.submissions'));

        $product = Product::where('barcode', '7791234567897')->firstOrFail();
        $submission->refresh();
        $this->assertSame('approved', $submission->status);
        $this->assertSame($product->id, $submission->product_id);
        $traces = $product->ingredients()->wherePivot('is_trace', true)->pluck('name')->all();
        $this->assertSame(['maní'], $traces);
        $this->assertSame(3, $product->ingredients()->count());
    }

    public function test_el_administrador_rechaza_una_carga(): void
    {
        $user = User::factory()->create();
        $admin = $this->admin();
        $this->ocrReads([]);
        $this->submit($user)->assertCreated();
        $submission = ProductSubmission::first();

        $this->actingAs($admin)->post("/submissions/{$submission->id}/reject", ['note' => 'Foto ilegible'])->assertRedirect();

        $this->assertSame('rejected', $submission->fresh()->status);
        $this->assertFalse(Product::where('barcode', '7791234567897')->exists());
    }

    public function test_un_usuario_comun_no_ve_las_fotos_de_las_cargas(): void
    {
        $user = User::factory()->create();
        $this->ocrReads([]);
        $this->submit($user)->assertCreated();
        $submission = ProductSubmission::first();

        $this->actingAs($user)->get("/submissions/{$submission->id}/photo/ingredientes")->assertRedirect(route('login.show'));
    }

    public function test_las_paginas_del_panel_se_ven(): void
    {
        $user = User::factory()->create();
        $admin = $this->admin();
        $this->ocrReads([['nombre' => 'Azúcar', 'is_trace' => false], ['nombre' => 'Maní', 'is_trace' => true]]);
        $this->submit($user)->assertCreated();
        $submission = ProductSubmission::first();

        $this->actingAs($admin)->get('/submissions')->assertOk()->assertSee('Alfajor de maicena');
        $this->actingAs($admin)->get("/submissions/{$submission->id}")->assertOk()->assertSee('puede contener: Maní');
        $this->actingAs($admin)->get("/submissions/{$submission->id}/photo/ingredientes")->assertOk();
        $this->actingAs($admin)->get('/reports')->assertOk()->assertSee('Reportes de productos');
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $roleId = DB::table('roles')->where('name', 'admin')->value('id') ?? DB::table('roles')->insertGetId(['name' => 'admin']);
        DB::table('role_user')->insert(['user_id' => $admin->id, 'role_id' => $roleId]);

        return $admin;
    }
}
