<?php

namespace Tests\Feature\Groups;

use App\Models\Group;
use App\Models\Profile;
use App\Models\User;
use App\Services\GroupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Hogar, grupos y eventos: quiénes cuentan al escanear. */
class GroupsTest extends TestCase
{
    use RefreshDatabase;

    /** Ana, con su perfil, un hijo sin cuenta y Leo (otra cuenta) vinculado. */
    private function family(): array
    {
        $ana = User::factory()->create();
        $main = Profile::factory()->forOwner($ana)->create(['is_main' => true, 'name' => 'Ana']);
        $nene = Profile::factory()->forOwner($ana)->create(['name' => 'Nene']);
        $leo = User::factory()->create();
        $leoProfile = Profile::factory()->forOwner($leo)->create(['is_main' => true, 'name' => 'Leo']);
        DB::table('profile_user')->insert(['profile_id' => $leoProfile->id, 'user_id' => $ana->id, 'can_edit' => false]);
        app(GroupService::class)->addToHome($ana, $leoProfile->id);

        return [$ana, $main, $nene, $leo, $leoProfile];
    }

    private function scanIds(User $user): array
    {
        return $user->scanProfiles()->pluck('profiles.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    }

    public function test_el_hogar_existe_siempre_va_primero_y_no_se_borra(): void
    {
        [$ana, , $nene, , $leoProfile] = $this->family();

        $groups = $this->actingAs($ana)->getJson('/api/groups')->assertOk()->json();
        $this->assertSame('home', $groups[0]['kind']);
        $this->assertFalse($groups[0]['deletable']);
        $this->assertEqualsCanonicalizing([$nene->id, $leoProfile->id], $groups[0]['profile_ids']);

        $this->actingAs($ana)->deleteJson("/api/groups/{$groups[0]['id']}")->assertStatus(422);
    }

    public function test_al_escanear_cuenta_el_perfil_propio_y_los_grupos_activos(): void
    {
        [$ana, $main, $nene, , $leoProfile] = $this->family();
        $this->assertSame(collect([$main->id, $nene->id, $leoProfile->id])->sort()->values()->all(), $this->scanIds($ana));

        $club = $this->actingAs($ana)->postJson('/api/groups', ['name' => 'Club', 'kind' => 'group', 'profile_ids' => [$leoProfile->id]])->assertCreated()->json();
        // Solo el club: el perfil propio sigue contando.
        $this->actingAs($ana)->putJson('/api/groups/active', ['ids' => [$club['id']]])->assertOk();
        $this->assertSame(collect([$main->id, $leoProfile->id])->sort()->values()->all(), $this->scanIds($ana));

        // Ningún grupo: solo el perfil propio.
        $this->actingAs($ana)->putJson('/api/groups/active', ['ids' => []])->assertOk();
        $this->assertSame([$main->id], $this->scanIds($ana));
        $listed = collect($this->actingAs($ana)->getJson('/api/user-profiles')->json());
        $this->assertTrue($listed->firstWhere('id', $nene->id)['hidden']);
        $this->assertFalse($listed->firstWhere('id', $main->id)['hidden']);
        $this->assertTrue($listed->firstWhere('id', $leoProfile->id)['has_account']);
        $this->assertFalse($listed->firstWhere('id', $nene->id)['has_account']);
    }

    public function test_un_evento_necesita_fecha_y_al_vencer_deja_de_contar_y_se_borra(): void
    {
        [$ana, $main, , , $leoProfile] = $this->family();
        $this->actingAs($ana)->postJson('/api/groups', ['name' => 'Cena', 'kind' => 'event', 'profile_ids' => [$leoProfile->id]])->assertStatus(422);
        $this->actingAs($ana)->postJson('/api/groups', ['name' => 'Cena', 'kind' => 'event', 'ends_at' => now()->subDay()->toIso8601String()])->assertStatus(422);

        $event = $this->actingAs($ana)->postJson('/api/groups', ['name' => 'Cena', 'kind' => 'event', 'ends_at' => now()->addDays(2)->toIso8601String(), 'profile_ids' => [$leoProfile->id]])->assertCreated()->json();
        $this->actingAs($ana)->putJson('/api/groups/active', ['ids' => [$event['id']]])->assertOk();
        $this->assertSame(collect([$main->id, $leoProfile->id])->sort()->values()->all(), $this->scanIds($ana));

        $this->travel(3)->days();
        $this->assertSame([$main->id], $this->scanIds($ana));
        $this->assertSame(1, app(GroupService::class)->purgeExpired());
        $this->assertNull(Group::find($event['id']));
    }

    public function test_solo_se_agrupan_personas_propias(): void
    {
        [$ana, $main] = $this->family();
        $ajeno = Profile::factory()->forOwner(User::factory()->create())->create(['is_main' => true]);

        $this->actingAs($ana)->postJson('/api/groups', ['name' => 'X', 'kind' => 'group', 'profile_ids' => [$ajeno->id]])->assertStatus(422);
        // El perfil propio no se agrupa: cuenta siempre.
        $this->actingAs($ana)->postJson('/api/groups', ['name' => 'X', 'kind' => 'group', 'profile_ids' => [$main->id]])->assertStatus(422);
        $other = User::factory()->create();
        $group = $this->actingAs($ana)->postJson('/api/groups', ['name' => 'X', 'kind' => 'group'])->json();
        $this->actingAs($other)->putJson("/api/groups/{$group['id']}", ['name' => 'Y'])->assertNotFound();
    }

    public function test_quien_se_vincula_entra_al_hogar_y_al_irse_sale_de_los_grupos(): void
    {
        [$ana, , , $leo, $leoProfile] = $this->family();
        $club = $this->actingAs($ana)->postJson('/api/groups', ['name' => 'Club', 'kind' => 'group', 'profile_ids' => [$leoProfile->id]])->json();

        $this->actingAs($ana)->deleteJson("/api/profiles/{$leoProfile->id}/membership")->assertOk();

        $this->assertSame(0, DB::table('group_profile')->where('profile_id', $leoProfile->id)->count());
        $this->assertSame([], collect($this->actingAs($ana)->getJson('/api/groups')->json())->firstWhere('id', $club['id'])['profile_ids']);
    }
}
