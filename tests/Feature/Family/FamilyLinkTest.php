<?php

namespace Tests\Feature\Family;

use App\Models\Profile;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Vincular cuentas: quien agrega ve el perfil de la otra persona, siempre con su permiso. */
class FamilyLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('plans')->insert([
            ['id' => 1, 'name' => 'free', 'price_per_month' => 0, 'price_per_year' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'premium', 'price_per_month' => 4999, 'price_per_year' => 35988, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function account(string $name, bool $premium = false, ?\DateTimeInterface $createdAt = null): User
    {
        $user = User::factory()->create(['name' => $name] + ($createdAt ? ['created_at' => $createdAt] : []));
        Subscription::create(['user_id' => $user->id, 'plan_id' => $premium ? 2 : 1, 'subscription_end_timestamp' => $premium ? now()->addMonth() : null]);
        Profile::factory()->forOwner($user)->create(['name' => $name, 'is_main' => true]);

        return $user->fresh();
    }

    private function codeOf(User $user): string
    {
        return $this->actingAs($user)->getJson('/api/family/code')->assertOk()->json('code');
    }

    private function visibleNames(User $user): array
    {
        return collect($this->actingAs($user)->getJson('/api/user-profiles')->json())->pluck('name')->sort()->values()->all();
    }

    public function test_el_codigo_tiene_la_forma_aa_000_aaa_y_es_el_mismo_que_el_de_invitar(): void
    {
        $ana = $this->account('Ana');
        $code = $this->codeOf($ana);

        $this->assertMatchesRegularExpression('/^[A-Z]{2} [0-9]{3} [A-Z]{3}$/', $code);
        $this->assertSame($code, $this->actingAs($ana)->getJson('/api/referrals')->json('code'));
        $this->assertStringEndsWith('/vincular/'.str_replace(' ', '', $code), $this->actingAs($ana)->getJson('/api/family/code')->json('invite_url'));
    }

    public function test_con_el_codigo_llega_la_solicitud_y_al_aceptar_solo_quien_agrego_ve_al_otro(): void
    {
        $ana = $this->account('Ana', premium: true, createdAt: now()->subDays(60));
        $leo = $this->account('Leo', createdAt: now()->subDays(60));

        $leoCode = $this->codeOf($leo);
        $this->actingAs($ana)->postJson('/api/family/link-requests', ['code' => strtolower(str_replace(' ', '-', $leoCode))])->assertOk();

        $notification = collect($this->actingAs($leo)->getJson('/api/notifications')->json())->firstWhere('kind', 'link_request');
        $this->assertSame('Ana quiere sumarte a su familia', $notification['title']);
        $this->assertSame('pending', $notification['request_status']);
        $this->actingAs($leo)->getJson('/api/notifications/unread')->assertJsonPath('count', 1);

        $this->actingAs($leo)->postJson("/api/family/link-requests/{$notification['data']['request_id']}/accept")->assertOk();

        $this->assertSame(['Ana', 'Leo'], $this->visibleNames($ana));
        $this->assertSame(['Leo'], $this->visibleNames($leo));
        $this->assertSame('accepted', collect($this->actingAs($leo)->getJson('/api/notifications')->json())->firstWhere('kind', 'link_request')['request_status']);
        $this->assertSame('link_accepted', $this->actingAs($ana)->getJson('/api/notifications')->json('0.kind'));
        // Las cuentas viejas no cobran invitación.
        $this->assertSame(0, DB::table('referrals')->count());
    }

    public function test_rechazar_avisa_y_no_vincula(): void
    {
        $ana = $this->account('Ana', premium: true);
        $leo = $this->account('Leo');
        $leoCode = $this->codeOf($leo);
        $this->actingAs($ana)->postJson('/api/family/link-requests', ['code' => $leoCode])->assertOk();
        $requestId = $this->actingAs($leo)->getJson('/api/notifications')->json('0.data.request_id');

        $this->actingAs($leo)->postJson("/api/family/link-requests/{$requestId}/reject")->assertOk();
        $this->actingAs($leo)->postJson("/api/family/link-requests/{$requestId}/accept")->assertUnprocessable();

        $this->assertSame(['Ana'], $this->visibleNames($ana));
        $this->assertSame('link_rejected', $this->actingAs($ana)->getJson('/api/notifications')->json('0.kind'));
    }

    public function test_sin_premium_no_se_suman_personas(): void
    {
        $ana = $this->account('Ana');
        $leo = $this->account('Leo');

        $leoCode = $this->codeOf($leo);
        $anaCode = $this->codeOf($ana);
        $this->actingAs($ana)->postJson('/api/family/link-requests', ['code' => $leoCode])
            ->assertStatus(402)->assertJsonPath('premium_required', true);
        $this->actingAs($ana)->postJson('/api/family/link-requests', ['code' => $anaCode])->assertStatus(422);
        $this->actingAs($ana)->postJson('/api/family/link-requests', ['code' => 'XX 000 XXX'])->assertStatus(422);
    }

    public function test_aceptar_una_invitacion_vincula_y_cuenta_como_invitacion_para_la_cuenta_nueva(): void
    {
        $ana = $this->account('Ana', premium: true);
        $nueva = $this->account('Nueva');
        $code = str_replace(' ', '', $this->codeOf($ana));

        $this->actingAs($nueva)->getJson("/api/family/invitations/{$code}")->assertOk()->assertJsonPath('name', 'Ana');
        $this->actingAs($nueva)->postJson("/api/family/invitations/{$code}/accept")->assertOk();
        $this->actingAs($nueva)->postJson("/api/family/invitations/{$code}/accept")->assertUnprocessable();

        $this->assertSame(['Ana', 'Nueva'], $this->visibleNames($ana));
        $this->assertSame(1, DB::table('referrals')->where('referrer_id', $ana->id)->where('referred_id', $nueva->id)->count());
        $this->assertTrue($nueva->fresh()->isPremium());
        $this->assertContains('referral_reward', collect($this->actingAs($nueva)->getJson('/api/notifications')->json())->pluck('kind')->all());
    }

    public function test_la_pagina_de_la_invitacion_es_publica(): void
    {
        $ana = $this->account('Ana');
        $code = str_replace(' ', '', $this->codeOf($ana));
        auth()->forgetGuards();

        $this->get("/vincular/{$code}")->assertOk()->assertSee('Ana te invitó a su familia en ophi');
    }

    public function test_los_avisos_se_marcan_leidos_y_se_traen_los_nuevos(): void
    {
        $ana = $this->account('Ana', premium: true);
        $leo = $this->account('Leo');
        $leoCode = $this->codeOf($leo);
        $this->actingAs($ana)->postJson('/api/family/link-requests', ['code' => $leoCode])->assertOk();
        $first = $this->actingAs($leo)->getJson('/api/notifications')->json('0.id');

        $this->actingAs($leo)->postJson('/api/notifications/read-all')->assertOk();
        $this->actingAs($leo)->getJson('/api/notifications/unread')->assertJsonPath('count', 0);
        $this->assertSame([], $this->actingAs($leo)->getJson("/api/notifications?after_id={$first}")->json());
    }

    public function test_se_puede_reenviar_tres_veces_cada_24_horas_y_eliminar(): void
    {
        $ana = $this->account('Ana', premium: true);
        $leo = $this->account('Leo');
        $leoCode = $this->codeOf($leo);
        $this->actingAs($ana)->postJson('/api/family/link-requests', ['code' => $leoCode])->assertOk();
        $sent = $this->actingAs($ana)->getJson('/api/family/link-requests/sent')->assertOk()->json('0');
        $this->assertSame('Leo', $sent['name']);
        $this->assertSame(3, $sent['resends_left']);
        $this->assertNotNull($sent['next_resend_at']);

        // Antes de las 24 horas, no.
        $this->actingAs($ana)->postJson("/api/family/link-requests/{$sent['id']}/resend")->assertUnprocessable();
        for ($i = 0; $i < 3; $i++) {
            $this->travel(25)->hours();
            $this->actingAs($ana)->postJson("/api/family/link-requests/{$sent['id']}/resend")->assertOk();
        }
        $this->travel(25)->hours();
        $this->actingAs($ana)->postJson("/api/family/link-requests/{$sent['id']}/resend")->assertUnprocessable();
        $this->assertSame(0, $this->actingAs($ana)->getJson('/api/family/link-requests/sent')->json('0.resends_left'));

        // A Leo le queda un solo aviso en la campana (el último), no cuatro.
        $this->assertCount(1, collect($this->actingAs($leo)->getJson('/api/notifications')->json())->where('kind', 'link_request'));

        $this->actingAs($ana)->deleteJson("/api/family/link-requests/{$sent['id']}")->assertOk();
        $this->assertSame([], $this->actingAs($ana)->getJson('/api/family/link-requests/sent')->json());
        $this->assertCount(0, collect($this->actingAs($leo)->getJson('/api/notifications')->json())->where('kind', 'link_request'));
        $this->actingAs($leo)->postJson("/api/family/link-requests/{$sent['id']}/accept")->assertUnprocessable();
    }

    public function test_solo_quien_la_mando_la_reenvia_o_la_elimina(): void
    {
        $ana = $this->account('Ana', premium: true);
        $leo = $this->account('Leo');
        $leoCode = $this->codeOf($leo);
        $this->actingAs($ana)->postJson('/api/family/link-requests', ['code' => $leoCode])->assertOk();
        $id = $this->actingAs($ana)->getJson('/api/family/link-requests/sent')->json('0.id');

        $this->actingAs($leo)->deleteJson("/api/family/link-requests/{$id}")->assertNotFound();
        $this->actingAs($leo)->postJson("/api/family/link-requests/{$id}/resend")->assertNotFound();
    }

    private function link(User $ana, User $leo): void
    {
        $leoCode = $this->codeOf($leo);
        $this->actingAs($ana)->postJson('/api/family/link-requests', ['code' => $leoCode])->assertOk();
        $requestId = collect($this->actingAs($leo)->getJson('/api/notifications')->json())->firstWhere('kind', 'link_request')['data']['request_id'];
        $this->actingAs($leo)->postJson("/api/family/link-requests/{$requestId}/accept")->assertOk();
    }

    public function test_si_la_persona_vinculada_sale_del_hogar_se_avisa_a_quien_la_tenia(): void
    {
        $ana = $this->account('Ana', premium: true);
        $leo = $this->account('Leo');
        $this->link($ana, $leo);
        $leoProfile = Profile::where('owner_id', $leo->id)->first();

        $this->actingAs($leo)->deleteJson("/api/profiles/{$leoProfile->id}/members/{$ana->id}")->assertOk();

        $notification = $this->actingAs($ana)->getJson('/api/notifications')->json('0');
        $this->assertSame('family_left', $notification['kind']);
        $this->assertSame('Leo salió de tu hogar', $notification['title']);
        $this->assertSame(['Ana'], $this->visibleNames($ana));
    }

    public function test_si_quien_agrego_saca_a_la_persona_se_le_avisa_a_ella(): void
    {
        $ana = $this->account('Ana', premium: true);
        $leo = $this->account('Leo');
        $this->link($ana, $leo);
        $leoProfile = Profile::where('owner_id', $leo->id)->first();

        $this->actingAs($ana)->deleteJson("/api/profiles/{$leoProfile->id}/membership")->assertOk();

        $notification = $this->actingAs($leo)->getJson('/api/notifications')->json('0');
        $this->assertSame('family_left', $notification['kind']);
        $this->assertSame('Ana te quitó de su hogar', $notification['title']);
        // Salir dos veces no vuelve a avisar.
        $this->actingAs($ana)->deleteJson("/api/profiles/{$leoProfile->id}/membership")->assertNotFound();
        $this->assertSame(1, collect($this->actingAs($leo)->getJson('/api/notifications')->json())->where('kind', 'family_left')->count());
    }
}
