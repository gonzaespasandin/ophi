<?php

namespace Tests\Feature\ShoppingList;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** La lista de compras: la propia y la de quien te compartió un perfil. */
class ShoppingListTest extends TestCase
{
    use RefreshDatabase;

    private function product(): Product
    {
        $brand = Brand::create(['name' => 'Marca']);
        $category = Category::create(['name' => 'CAFÉ']);

        return Product::create(['name' => 'Café', 'barcode' => '7790000000017', 'brand_id' => $brand->id, 'category_id' => $category->id, 'origin' => 'Argentina']);
    }

    public function test_cada_cuenta_tiene_su_lista_con_productos_y_texto_libre(): void
    {
        $ana = User::factory()->create(['name' => 'Ana']);
        $product = $this->product();

        $this->actingAs($ana)->postJson("/api/shopping-lists/{$ana->id}/items", ['product_id' => $product->id])->assertCreated();
        $this->actingAs($ana)->postJson("/api/shopping-lists/{$ana->id}/items", ['product_id' => $product->id])->assertCreated();
        $this->actingAs($ana)->postJson("/api/shopping-lists/{$ana->id}/items", ['text' => 'pan'])->assertCreated();

        $lists = $this->actingAs($ana)->getJson('/api/shopping-lists')->assertOk()->json();
        $this->assertCount(1, $lists);
        $this->assertTrue($lists[0]['mine']);
        // El mismo producto pendiente no se repite.
        $this->assertSame(['pan', null], array_column($lists[0]['items'], 'text'));
        $this->assertSame('Café', $lists[0]['items'][1]['product']['name']);
    }

    public function test_quien_se_sumo_a_un_perfil_ve_y_edita_la_lista_de_esa_familia(): void
    {
        $ana = User::factory()->create(['name' => 'Ana']);
        $leo = User::factory()->create(['name' => 'Leo']);
        $profile = Profile::factory()->forOwner($ana)->create();
        $profile->sharedUsers()->attach($leo->id, ['can_edit' => true]);

        $item = $this->actingAs($leo)->postJson("/api/shopping-lists/{$ana->id}/items", ['text' => 'leche sin lactosa'])->assertCreated()->json();

        $lists = collect($this->actingAs($ana)->getJson('/api/shopping-lists')->json());
        $this->assertSame('Leo', $lists->firstWhere('mine', true)['items'][0]['added_by_name']);

        $this->actingAs($ana)->patchJson("/api/shopping-list-items/{$item['id']}", ['checked' => true])->assertOk()->assertJsonPath('checked', true);
        $this->actingAs($leo)->deleteJson("/api/shopping-lists/{$ana->id}/checked")->assertNoContent();
        $this->assertSame([], $this->actingAs($ana)->getJson('/api/shopping-lists')->json('0.items'));

        $leoLists = collect($this->actingAs($leo)->getJson('/api/shopping-lists')->json());
        $this->assertSame([$leo->id, $ana->id], $leoLists->pluck('owner_id')->all());
        $this->assertSame('Ana', $leoLists->firstWhere('owner_id', $ana->id)['owner_name']);
    }

    public function test_sin_perfil_compartido_no_se_ve_ni_se_toca(): void
    {
        $ana = User::factory()->create();
        $extrano = User::factory()->create();
        $item = $this->actingAs($ana)->postJson("/api/shopping-lists/{$ana->id}/items", ['text' => 'pan'])->json();

        $this->actingAs($extrano)->postJson("/api/shopping-lists/{$ana->id}/items", ['text' => 'algo'])->assertNotFound();
        $this->actingAs($extrano)->patchJson("/api/shopping-list-items/{$item['id']}", ['checked' => true])->assertNotFound();
        $this->actingAs($extrano)->deleteJson("/api/shopping-list-items/{$item['id']}")->assertNotFound();
        $this->actingAs($extrano)->postJson("/api/shopping-lists/{$extrano->id}/items", [])->assertUnprocessable();
    }
}
