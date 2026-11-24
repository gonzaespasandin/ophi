<?php

namespace Tests\Feature\Metrics;

use App\Models\MetricEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** El embudo de premium: las apps cuentan pasos y el panel los muestra, sin saber quién fue. */
class PremiumFunnelTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::factory()->create();
        $roleId = DB::table('roles')->where('name', 'admin')->value('id') ?? DB::table('roles')->insertGetId(['name' => 'admin']);
        DB::table('role_user')->insert(['user_id' => $admin->id, 'role_id' => $roleId]);

        return $admin;
    }

    public function test_guarda_el_paso_sin_el_usuario(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson('/api/metrics/events', ['name' => 'paywall_cta', 'reason' => 'history', 'period' => 'annual', 'platform' => 'android'])
            ->assertNoContent();

        $event = MetricEvent::sole();
        $this->assertSame(['paywall_cta', 'history', 'annual', 'android'], [$event->name, $event->reason, $event->period, $event->platform]);
        $this->assertArrayNotHasKey('user_id', $event->getAttributes());
    }

    public function test_rechaza_pasos_que_no_existen_y_pide_sesion(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson('/api/metrics/events', ['name' => 'cualquier_cosa', 'platform' => 'android'])
            ->assertUnprocessable();
        auth()->forgetGuards();
        $this->postJson('/api/metrics/events', ['name' => 'paywall_view', 'platform' => 'android'])->assertUnauthorized();
        $this->assertSame(0, MetricEvent::count());
    }

    public function test_los_planes_son_publicos(): void
    {
        DB::table('plans')->insert([
            ['id' => 1, 'name' => 'free', 'price_per_month' => 0, 'price_per_year' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'premium', 'price_per_month' => 4999, 'price_per_year' => 39999, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->getJson('/api/plans')->assertOk()->assertJsonPath('1.name', 'premium')->assertJsonPath('1.price_per_year', '39999.00');
    }

    public function test_el_panel_muestra_el_embudo_por_motivo(): void
    {
        foreach ([['paywall_view', 'history', null], ['paywall_view', 'history', null], ['paywall_cta', 'history', null], ['purchase', 'history', 'success'], ['purchase', 'offline', 'canceled']] as [$name, $reason, $result]) {
            MetricEvent::create(['name' => $name, 'reason' => $reason, 'result' => $result, 'period' => 'annual', 'platform' => 'android']);
        }
        MetricEvent::create(['name' => 'paywall_view', 'reason' => 'history', 'platform' => 'android'])->forceFill(['created_at' => now()->subDays(40)])->save();

        $response = $this->actingAs($this->admin())->get('/metrics')->assertOk();

        $funnel = $response->viewData('funnel');
        $this->assertSame(['views' => 2, 'taps' => 1, 'purchases' => 1], $funnel['history']);
        $this->assertSame(['views' => 0, 'taps' => 0, 'purchases' => 0], $funnel['offline']);
        $this->assertEquals(1, $response->viewData('periods')['annual']);
        $response->assertSee('Historial completo');
    }

    public function test_el_panel_es_solo_para_admins(): void
    {
        // Como el resto del panel: a quien no es admin lo manda afuera.
        $this->actingAs(User::factory()->create())->get('/metrics')->assertRedirect();
    }
}
