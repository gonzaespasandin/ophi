<?php

namespace Tests\Feature\Product;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Report;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** "Reportar un error" en la ficha de producto de las apps. */
class ProductReportTest extends TestCase
{
    use RefreshDatabase;

    private function product(): Product
    {
        $brand = Brand::create(['name' => 'Marca']);
        $category = Category::create(['name' => 'Galletitas']);

        return Product::create(['name' => 'Galletitas de agua', 'barcode' => '7790000000017', 'brand_id' => $brand->id, 'category_id' => $category->id, 'origin' => 'Argentina']);
    }

    public function test_el_usuario_reporta_un_producto(): void
    {
        $user = User::factory()->create();
        $product = $this->product();

        $this->actingAs($user)->postJson("/api/products/{$product->id}/reports", [
            'reason' => 'missing_allergen',
            'comment' => 'Dice "puede contener maní" en el envase',
        ])->assertCreated();

        $report = Report::first();
        $this->assertSame($product->id, $report->product_id);
        $this->assertSame('missing_allergen', $report->reason);
        $this->assertSame('published', $report->status);
        $this->assertStringContainsString('maní', $report->body);
    }

    public function test_enviar_dos_veces_no_duplica_el_reporte(): void
    {
        $user = User::factory()->create();
        $product = $this->product();

        $this->actingAs($user)->postJson("/api/products/{$product->id}/reports", ['reason' => 'wrong_product'])->assertCreated();
        $this->actingAs($user)->postJson("/api/products/{$product->id}/reports", ['reason' => 'wrong_product'])->assertOk();

        $this->assertSame(1, Report::count());
    }

    public function test_el_motivo_es_obligatorio_y_tiene_que_ser_valido(): void
    {
        $user = User::factory()->create();
        $product = $this->product();

        $this->actingAs($user)->postJson("/api/products/{$product->id}/reports", ['reason' => 'cualquiera'])
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
    }

    public function test_sin_sesion_no_se_puede_reportar(): void
    {
        $product = $this->product();

        $this->postJson("/api/products/{$product->id}/reports", ['reason' => 'other'])->assertUnauthorized();
    }
}
