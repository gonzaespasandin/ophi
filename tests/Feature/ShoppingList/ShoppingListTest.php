<?php

namespace Tests\Feature\ShoppingList;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Profile;
use App\Models\User;
use App\Services\GroupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Listas de compras: varias por cuenta, con nombre, y las de las personas del Hogar. */
class ShoppingListTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $name = 'Café', string $barcode = '7790000000017'): Product
    {
        $brand = Brand::firstOrCreate(['name' => 'Marca']);
        $category = Category::firstOrCreate(['name' => 'CAFÉ']);

        return Product::create(['name' => $name, 'barcode' => $barcode, 'brand_id' => $brand->id, 'category_id' => $category->id, 'origin' => 'Argentina']);
    }

    private function newList(User $user, string $name): array
    {
        return $this->actingAs($user)->postJson('/api/shopping-lists', ['name' => $name])->assertCreated()->json();
    }

    /** Leo tiene a Ana (con su cuenta) en su Hogar. */
    private function home(): array
    {
        $ana = User::factory()->create(['name' => 'Ana']);
        $leo = User::factory()->create(['name' => 'Leo']);
        $profile = Profile::factory()->forOwner($ana)->create(['is_main' => true]);
        DB::table('profile_user')->insert(['profile_id' => $profile->id, 'user_id' => $leo->id, 'can_edit' => false]);
        app(GroupService::class)->addToHome($leo, $profile->id);

        return [$ana, $leo, $profile];
    }

    public function test_varias_listas_con_nombre_y_productos_de_la_base(): void
    {
        $ana = User::factory()->create(['name' => 'Ana']);
        $product = $this->product();
        $super = $this->newList($ana, 'Súper del sábado');
        $farmacia = $this->newList($ana, 'Dietética');
        $this->actingAs($ana)->postJson('/api/shopping-lists', ['name' => ''])->assertUnprocessable();

        $this->actingAs($ana)->postJson("/api/shopping-lists/{$super['id']}/items", ['product_id' => $product->id])->assertCreated();
        $this->actingAs($ana)->postJson("/api/shopping-lists/{$super['id']}/items", ['product_id' => $product->id])->assertCreated();
        $this->actingAs($ana)->postJson("/api/shopping-lists/{$super['id']}/items", ['text' => 'pan'])->assertUnprocessable();

        $lists = collect($this->actingAs($ana)->getJson('/api/shopping-lists')->assertOk()->json());
        $this->assertCount(2, $lists);
        $this->assertCount(1, $lists->firstWhere('id', $super['id'])['items']);
        $this->assertSame('Café', $lists->firstWhere('id', $super['id'])['items'][0]['product']['name']);
        $this->assertSame([], $lists->firstWhere('id', $farmacia['id'])['items']);
        $this->assertTrue($lists->every(fn ($list) => $list['mine']));
    }

    public function test_al_comprar_todo_queda_tachada_y_reiniciar_la_destilda(): void
    {
        $ana = User::factory()->create();
        $list = $this->newList($ana, 'Semana');
        $cafe = $this->actingAs($ana)->postJson("/api/shopping-lists/{$list['id']}/items", ['product_id' => $this->product()->id])->json();
        $yerba = $this->actingAs($ana)->postJson("/api/shopping-lists/{$list['id']}/items", ['product_id' => $this->product('Yerba', '7790000000024')->id])->json();

        $this->actingAs($ana)->patchJson("/api/shopping-list-items/{$cafe['id']}", ['checked' => true])->assertOk();
        $this->assertFalse($this->actingAs($ana)->getJson('/api/shopping-lists')->json('0.completed'));
        $this->actingAs($ana)->patchJson("/api/shopping-list-items/{$yerba['id']}", ['checked' => true])->assertOk();
        $this->assertTrue($this->actingAs($ana)->getJson('/api/shopping-lists')->json('0.completed'));

        $reset = $this->actingAs($ana)->postJson("/api/shopping-lists/{$list['id']}/reset")->assertOk()->json();
        $this->assertFalse($reset['completed']);
        $this->assertSame([false, false], array_column($reset['items'], 'checked'));
    }

    public function test_solo_quien_la_creo_la_borra_o_la_renombra(): void
    {
        [$ana, $leo] = $this->home();
        $list = $this->newList($ana, 'Semana');

        $this->actingAs($leo)->deleteJson("/api/shopping-lists/{$list['id']}")->assertNotFound();
        $this->actingAs($leo)->patchJson("/api/shopping-lists/{$list['id']}", ['name' => 'X'])->assertNotFound();
        $this->actingAs($ana)->patchJson("/api/shopping-lists/{$list['id']}", ['name' => 'Mes'])->assertOk()->assertJsonPath('name', 'Mes');
        $this->actingAs($ana)->deleteJson("/api/shopping-lists/{$list['id']}")->assertNoContent();
        $this->assertSame([], $this->actingAs($ana)->getJson('/api/shopping-lists')->json());
    }

    public function test_se_ven_y_completan_las_listas_de_las_personas_del_hogar(): void
    {
        [$ana, $leo] = $this->home();
        $list = $this->newList($ana, 'Semana');
        $product = $this->product();

        $item = $this->actingAs($leo)->postJson("/api/shopping-lists/{$list['id']}/items", ['product_id' => $product->id])->assertCreated()->json();
        $this->actingAs($leo)->patchJson("/api/shopping-list-items/{$item['id']}", ['checked' => true])->assertOk();
        $this->actingAs($leo)->postJson("/api/shopping-lists/{$list['id']}/reset")->assertOk();

        $anaLists = collect($this->actingAs($ana)->getJson('/api/shopping-lists')->json());
        $this->assertSame('Leo', $anaLists->first()['items'][0]['added_by_name']);
        $leoLists = collect($this->actingAs($leo)->getJson('/api/shopping-lists')->json());
        $this->assertFalse($leoLists->firstWhere('id', $list['id'])['mine']);
        $this->assertSame('Ana', $leoLists->firstWhere('id', $list['id'])['owner_name']);
        // Ana no tiene a Leo en su Hogar: no ve sus listas.
        $leoList = $this->newList($leo, 'De Leo');
        $this->assertNull(collect($this->actingAs($ana)->getJson('/api/shopping-lists')->json())->firstWhere('id', $leoList['id']));
    }

    public function test_tocar_otra_vez_lo_saca_y_la_ficha_sabe_si_esta(): void
    {
        $ana = User::factory()->create();
        $product = $this->product();
        $list = $this->newList($ana, 'Semana');
        $this->actingAs($ana)->postJson("/api/shopping-lists/{$list['id']}/items", ['product_id' => $product->id])->assertCreated();

        $this->actingAs($ana)->getJson("/api/products/{$product->id}")->assertOk()->assertJsonPath('in_shopping_list', true);

        $this->actingAs($ana)->deleteJson("/api/shopping-lists/products/{$product->id}")->assertNoContent();
        $this->actingAs($ana)->getJson("/api/products/{$product->id}")->assertOk()->assertJsonPath('in_shopping_list', false);
    }

    public function test_fuera_del_hogar_no_se_ve_ni_se_toca(): void
    {
        $ana = User::factory()->create();
        $extrano = User::factory()->create();
        $product = $this->product();
        $list = $this->newList($ana, 'Semana');
        $item = $this->actingAs($ana)->postJson("/api/shopping-lists/{$list['id']}/items", ['product_id' => $product->id])->json();

        $this->actingAs($extrano)->postJson("/api/shopping-lists/{$list['id']}/items", ['product_id' => $product->id])->assertNotFound();
        $this->actingAs($extrano)->postJson("/api/shopping-lists/{$list['id']}/reset")->assertNotFound();
        $this->actingAs($extrano)->patchJson("/api/shopping-list-items/{$item['id']}", ['checked' => true])->assertNotFound();
        $this->actingAs($extrano)->deleteJson("/api/shopping-list-items/{$item['id']}")->assertNotFound();
        $this->actingAs($extrano)->deleteJson("/api/shopping-lists/products/{$product->id}")->assertNoContent();
        $this->assertTrue(app(\App\Services\ShoppingListService::class)->contains($ana, $product->id));
    }
}
