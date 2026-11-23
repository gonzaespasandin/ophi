<?php

namespace Tests\Feature\Profile;

use App\Models\Ingredient;
use App\Models\Profile;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Compartir el perfil de un hijo con la cuenta del otro padre. */
class ProfileSharingTest extends TestCase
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

    private function user(bool $premium = false): User
    {
        $user = User::factory()->create();
        Subscription::create(['user_id' => $user->id, 'plan_id' => $premium ? 2 : 1, 'subscription_end_timestamp' => now()->addMonth()]);

        return $user;
    }

    private function sharedChild(): array
    {
        $mom = $this->user(premium: true);
        $dad = $this->user();
        $child = Profile::factory()->forOwner($mom)->create(['name' => 'Juana', 'is_main' => false]);
        $code = $this->actingAs($mom)->postJson("/api/profiles/{$child->id}/share")->assertOk()->json('code');
        $this->actingAs($dad)->postJson('/api/profiles/join', ['code' => strtolower(substr($code, 0, 4)).'-'.substr($code, 4)])->assertOk();

        return [$mom, $dad, $child, $code];
    }

    public function test_quien_se_une_ve_el_perfil_compartido(): void
    {
        [$mom, $dad, $child] = $this->sharedChild();

        $listed = collect($this->actingAs($dad)->getJson('/api/user-profiles')->json())->firstWhere('id', $child->id);
        $this->assertNotNull($listed);
        $this->assertTrue($listed['shared']);
        $this->assertSame($mom->name, $listed['owner_name']);
        $this->assertArrayNotHasKey('share_token', $listed);

        $own = collect($this->actingAs($mom)->getJson('/api/user-profiles')->json())->firstWhere('id', $child->id);
        $this->assertFalse($own['shared']);
        $this->assertSame(1, $own['shared_with_count']);
    }

    public function test_quien_se_une_edita_solo_las_restricciones(): void
    {
        [, $dad, $child] = $this->sharedChild();
        $gluten = new Ingredient();
        $gluten->name = 'gluten';
        $gluten->save();

        $this->actingAs($dad)->putJson("/api/profiles/{$child->id}", ['name' => 'Otro nombre', 'ingredients' => [$gluten->id]])->assertOk();

        $child->refresh();
        $this->assertSame('Juana', $child->name);
        $this->assertSame([$gluten->id], $child->ingredients()->pluck('ingredients.id')->all());
        $this->actingAs($dad)->deleteJson("/api/profiles/{$child->id}")->assertNotFound();
    }

    public function test_solo_premium_puede_compartir(): void
    {
        $free = $this->user();
        $profile = Profile::factory()->forOwner($free)->create();

        $this->actingAs($free)->postJson("/api/profiles/{$profile->id}/share")->assertForbidden();
    }

    public function test_un_codigo_invalido_o_revocado_no_sirve(): void
    {
        [$mom, , $child, $code] = $this->sharedChild();
        $other = $this->user();

        $this->actingAs($other)->postJson('/api/profiles/join', ['code' => 'NOEXISTE'])->assertUnprocessable();
        $this->actingAs($mom)->deleteJson("/api/profiles/{$child->id}/share")->assertOk()->assertJsonPath('code', null);
        $this->actingAs($other)->postJson('/api/profiles/join', ['code' => $code])->assertUnprocessable();
    }

    public function test_el_duenio_saca_a_alguien_y_quien_se_unio_puede_salir(): void
    {
        [$mom, $dad, $child] = $this->sharedChild();

        $this->actingAs($mom)->getJson("/api/profiles/{$child->id}/share")->assertJsonPath('members.0.id', $dad->id);
        $this->actingAs($mom)->deleteJson("/api/profiles/{$child->id}/members/{$dad->id}")->assertOk()->assertJsonCount(0, 'members');
        $this->assertNull(collect($this->actingAs($dad)->getJson('/api/user-profiles')->json())->firstWhere('id', $child->id));

        $code = $this->actingAs($mom)->postJson("/api/profiles/{$child->id}/share")->json('code');
        $this->actingAs($dad)->postJson('/api/profiles/join', ['code' => $code])->assertOk();
        $this->actingAs($dad)->deleteJson("/api/profiles/{$child->id}/membership")->assertOk();
        $this->assertNull(collect($this->actingAs($dad)->getJson('/api/user-profiles')->json())->firstWhere('id', $child->id));
    }

    public function test_no_se_puede_unir_a_un_perfil_propio_ni_ver_el_codigo_ajeno(): void
    {
        [$mom, $dad, $child, $code] = $this->sharedChild();

        $this->actingAs($mom)->postJson('/api/profiles/join', ['code' => $code])->assertUnprocessable();
        $this->actingAs($dad)->getJson("/api/profiles/{$child->id}/share")->assertNotFound();
    }
}
