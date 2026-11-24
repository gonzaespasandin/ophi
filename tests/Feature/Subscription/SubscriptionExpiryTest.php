<?php

namespace Tests\Feature\Subscription;

use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use App\Services\GooglePlay\GooglePlayClient;
use App\Services\GooglePlay\GooglePlaySubscription;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Fakes\FakeGooglePlayClient;
use Tests\TestCase;

/** Premium vence: Google Play se renueva o pasa a gratis; el resto vence en su fecha. */
class SubscriptionExpiryTest extends TestCase
{
    use RefreshDatabase;

    private FakeGooglePlayClient $google;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('plans')->insert([
            ['id' => 1, 'name' => 'free', 'price_per_month' => 0, 'price_per_year' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'premium', 'price_per_month' => 4999, 'price_per_year' => 35988, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->google = new FakeGooglePlayClient();
        $this->app->instance(GooglePlayClient::class, $this->google);
    }

    private function premium(?\DateTimeInterface $end, string $method = 'manual', ?string $token = null): User
    {
        $user = User::factory()->create();
        $payment = Payment::create(['user_id' => $user->id, 'amount' => 0, 'type' => 'trial', 'method' => $method, 'metadata' => $token ? ['purchase_token' => $token] : []]);
        Subscription::create(['user_id' => $user->id, 'plan_id' => 2, 'payment_id' => $payment->id, 'subscription_end_timestamp' => $end]);
        $roleId = DB::table('roles')->where('name', 'premium')->value('id') ?? DB::table('roles')->insertGetId(['name' => 'premium']);
        DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => $roleId]);

        return $user->fresh();
    }

    private function google(string $state, string $expires, string $basePlan = 'mensual'): GooglePlaySubscription
    {
        return new GooglePlaySubscription(state: $state, productId: 'ophi_premium', expiresAt: CarbonImmutable::parse($expires), obfuscatedAccountId: null, acknowledged: true, basePlanId: $basePlan);
    }

    public function test_vencida_por_fecha_ya_no_es_premium_y_la_tarea_la_pasa_a_gratis(): void
    {
        $web = $this->premium(now()->subDay());
        $vigente = $this->premium(now()->addDays(10));
        $sinFecha = $this->premium(null);

        $this->assertFalse($web->isPremium());
        $this->artisan('subscriptions:sync')->assertSuccessful();

        $this->assertSame(1, (int) Subscription::where('user_id', $web->id)->value('plan_id'));
        $this->assertFalse(DB::table('role_user')->where('user_id', $web->id)->join('roles', 'roles.id', '=', 'role_user.role_id')->where('roles.name', 'premium')->exists());
        $this->assertTrue($vigente->fresh()->isPremium());
        // Sin fecha de vencimiento (dada a mano, sin plazo) no se toca.
        $this->assertTrue($sinFecha->fresh()->isPremium());
    }

    public function test_google_play_renovada_se_extiende_y_registra_el_cobro(): void
    {
        $user = $this->premium(now()->addHour(), 'google_play', 'tok-1');
        $next = now()->addMonth()->toIso8601String();
        $this->google->subscriptions['tok-1'] = $this->google('SUBSCRIPTION_STATE_ACTIVE', $next, 'anual');

        $this->artisan('subscriptions:sync')->assertSuccessful();

        $subscription = Subscription::where('user_id', $user->id)->sole();
        $this->assertSame(2, (int) $subscription->plan_id);
        $this->assertEqualsWithDelta(CarbonImmutable::parse($next)->timestamp, $subscription->subscription_end_timestamp->timestamp, 1);
        $renewal = Payment::where('user_id', $user->id)->where('type', 'transaction')->sole();
        $this->assertEquals(35988, $renewal->amount);
        $this->assertSame('google_play_renewal', $renewal->metadata['source']);
    }

    public function test_google_play_cancelada_pasa_a_gratis_al_vencer(): void
    {
        $user = $this->premium(now()->subMinutes(5), 'google_play', 'tok-2');
        $this->google->subscriptions['tok-2'] = $this->google('SUBSCRIPTION_STATE_EXPIRED', now()->subMinutes(5)->toIso8601String());

        $this->artisan('subscriptions:sync')->assertSuccessful();

        $this->assertSame(1, (int) Subscription::where('user_id', $user->id)->value('plan_id'));
    }

    public function test_si_google_no_responde_espera_unos_dias_antes_de_pasar_a_gratis(): void
    {
        $reciente = $this->premium(now()->subHours(3), 'google_play', 'sin-respuesta-1');
        $vieja = $this->premium(now()->subDays(4), 'google_play', 'sin-respuesta-2');

        $this->artisan('subscriptions:sync')->assertSuccessful();

        $this->assertSame(2, (int) Subscription::where('user_id', $reciente->id)->value('plan_id'));
        $this->assertSame(1, (int) Subscription::where('user_id', $vieja->id)->value('plan_id'));
    }

    public function test_la_app_ve_el_plan_al_dia_apenas_vence(): void
    {
        $user = $this->premium(now()->subMinute(), 'google_play', 'tok-3');
        $this->google->subscriptions['tok-3'] = $this->google('SUBSCRIPTION_STATE_ACTIVE', now()->addMonth()->toIso8601String());

        $this->actingAs($user)->getJson('/api/subscription')->assertOk()->assertJsonPath('plan_id', 2);
        $this->assertTrue($user->fresh()->isPremium());

        $web = $this->premium(now()->subMinute());
        $this->actingAs($web)->getJson('/api/subscription')->assertOk()->assertJsonPath('plan_id', 1);
    }
}
