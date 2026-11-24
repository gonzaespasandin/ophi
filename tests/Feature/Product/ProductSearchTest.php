<?php

namespace Tests\Feature\Product;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** El buscador: con letras busca nombre y marca; solo números, código de barras o RNPA. */
class ProductSearchTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $name, string $brand, string $barcode, ?string $rnpa = null): Product
    {
        $category = Category::firstOrCreate(['name' => 'CAFÉ']);

        return Product::create(['name' => $name, 'barcode' => $barcode, 'rnpa' => $rnpa, 'brand_id' => Brand::firstOrCreate(['name' => $brand])->id, 'category_id' => $category->id, 'origin' => 'Argentina']);
    }

    public function test_letras_buscan_nombre_y_marca_y_numeros_codigo_o_rnpa(): void
    {
        $this->product('Galletitas de arroz', 'Marca 7791', '7791234567897', '2500012345');
        $this->product('Yerba suave', 'Dulce Casa', '7790000000017', '0400099999');
        $user = User::factory()->create();

        $this->assertSame(['Galletitas de arroz'], array_column($this->actingAs($user)->getJson('/api/products/search?q=arroz')->json('data'), 'name'));
        $this->assertSame(['Yerba suave'], array_column($this->actingAs($user)->getJson('/api/products/search?q=dulce')->json('data'), 'name'));
        // "7791" con letras al lado es un nombre: no se busca en los códigos.
        $this->assertSame(['Galletitas de arroz'], array_column($this->actingAs($user)->getJson('/api/products/search?q=Marca 7791')->json('data'), 'name'));
        $this->assertSame(['Galletitas de arroz'], array_column($this->actingAs($user)->getJson('/api/products/search?q=7791234')->json('data'), 'name'));
        $this->assertSame(['Yerba suave'], array_column($this->actingAs($user)->getJson('/api/products/search?q=04-00099')->json('data'), 'name'));
        $this->assertSame(['Yerba suave'], array_column($this->actingAs($user)->getJson('/api/products/matchedname/400099')->json(), 'name'));
    }
}
