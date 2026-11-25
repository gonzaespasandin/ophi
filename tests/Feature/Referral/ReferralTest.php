<?php

namespace Tests\Feature\Referral;

use App\Models\Payment;
use App\Models\PremiumGrant;
use App\Models\Referral;
use App\Models\Subscription;
use App\Models\User;
use App\Services\GooglePlay\GooglePlayClient;
use App\Services\GooglePlay\GooglePlaySubscription;
use App\Services\ReferralService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Fakes\FakeGooglePlayClient;
use Tests\TestCase;

/**
 * Referidos: al registrarse con el código de otra cuenta, las dos reciben un
 * mes de premium. El código tiene límite según cómo paga quien invita.
 */
class ReferralTest extends TestCase
{
    use RefreshDatabase;

    private FakeGooglePlayClient $google;

    private int $registered = 0;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('plans')->insert([
            ['id' => 1, 'name' => 'free', 'price_per_month' => 0, 'price_per_year' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'premium', 'price_per_month' => 4999, 'price_per_year' => 59988, 'created_at' => now(), 'updated_at' => now()],
        ]);
        config(['services.google_play.annual_base_plan_id' => 'anual']);
        $this->google = new FakeGooglePlayClient();
        $this->app->instance(GooglePlayClient::class, $this->google);
    }

    private function user(string $name = 'Ana'): User
    {
        $user = User::factory()->create(['name' => $name]);
        Subscription::create(['user_id' => $user->id, 'plan_id' => 1]);

        return $user->fresh();
    }

    /** Una cuenta que paga premium en Google Play (mensual o anual), con vencimiento en $days días. */
    private function payer(string $basePlan = 'mensual', int $days = 10, string $type = 'transaction'): User
    {
        $user = User::factory()->create(['name' => 'Paga']);
        $token = 'tok-'.$user->id;
        $expires = CarbonImmutable::now()->addDays($days)->startOfSecond();
        $payment = Payment::create(['user_id' => $user->id, 'amount' => 4999, 'type' => $type, 'method' => 'google_play', 'metadata' => ['purchase_token' => $token, 'base_plan_id' => $basePlan]]);
        Subscription::create(['user_id' => $user->id, 'plan_id' => 2, 'payment_id' => $payment->id, 'subscription_end_timestamp' => $expires, 'auto_renovate' => true]);
        $this->google->subscriptions[$token] = new GooglePlaySubscription(state: 'SUBSCRIPTION_STATE_ACTIVE', productId: 'ophi_premium', expiresAt: $expires, obfuscatedAccountId: null, acknowledged: true, basePlanId: $basePlan, etag: 'e1');

        return $user->fresh();
    }

    private function codeOf(User $user): string
    {
        return $this->actingAs($user)->getJson('/api/referrals')->assertOk()->json('code');
    }

    private function register(?string $code, ?string $email = null): \Illuminate\Testing\TestResponse
    {
        $this->registered++;
        // Cada registro desde otra IP: el límite de registros por hora no es lo que se prueba acá.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.'.$this->registered]);
        auth()->forgetGuards();

        return $this->postJson('/api/register', [
            'terms_and_conditions' => true,
            'email' => $email ?? "nueva{$this->registered}@example.com",
            'name' => "Nueva {$this->registered}",
            'password' => 'Secreta123',
            'confirm_password' => 'Secreta123',
            'referral_code' => $code,
        ]);
    }

    public function test_el_codigo_es_largo_y_distinto_del_de_vincular(): void
    {
        $ana = $this->user();
        $code = $this->codeOf($ana);

        $this->assertMatchesRegularExpression('/^[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}$/', $code);
        $this->assertSame($code, $this->codeOf($ana));
        $this->assertNotSame($code, $this->actingAs($ana)->getJson('/api/family/code')->json('code'));
        $this->assertStringEndsWith('/invitar/'.str_replace('-', '', $code), $this->actingAs($ana)->getJson('/api/referrals')->json('share_url'));
        // El código no se ve en los datos de la cuenta.
        $this->assertArrayNotHasKey('referral_code', $this->actingAs($ana)->getJson('/api/user')->json() ?? []);
    }

    public function test_al_registrarse_con_el_codigo_los_dos_reciben_un_mes(): void
    {
        $ana = $this->user();
        $code = $this->codeOf($ana);

        $this->getJson('/api/referrals/codes/'.strtolower($code))->assertOk()->assertJsonPath('name', 'Ana');
        $response = $this->register(strtolower(str_replace('-', ' ', $code)))->assertCreated()->assertJsonPath('referral_reward_days', 30);

        $nueva = User::findOrFail($response->json('user.id'));
        $this->assertTrue($nueva->isPremium());
        $this->assertTrue($ana->fresh()->isPremium());
        $this->assertEqualsWithDelta(now()->addDays(30)->timestamp, PremiumGrant::where('user_id', $ana->id)->value('ends_at')->timestamp, 5);
        $this->actingAs($nueva)->getJson('/api/subscription')->assertJsonPath('grant.reason', 'referred');
        $this->actingAs($ana)->getJson('/api/referrals')->assertJsonPath('used', 1)->assertJsonPath('remaining', 1)->assertJsonPath('limit_period', 'lifetime');
        $this->assertSame('Ganaste 1 mes de premium', $this->actingAs($ana)->getJson('/api/notifications')->json('0.title'));
    }

    public function test_un_codigo_mal_escrito_no_crea_la_cuenta(): void
    {
        $this->register('AAAA-BBBB-CCCC-DDDD')->assertUnprocessable()->assertJsonValidationErrors('referral_code');
        $this->register('AA 000 AAA')->assertUnprocessable()->assertJsonValidationErrors('referral_code');
        $this->getJson('/api/referrals/codes/AAAABBBBCCCCDDDD')->assertNotFound();

        $this->assertSame(0, User::count());
        // Sin código, el registro sigue como siempre.
        $this->register(null)->assertCreated()->assertJsonPath('referral_reward_days', 0);
    }

    public function test_cada_email_usa_un_codigo_una_sola_vez_aunque_borre_la_cuenta(): void
    {
        $ana = $this->user();
        $code = $this->codeOf($ana);
        $id = $this->register($code, 'leo.perez@gmail.com')->assertCreated()->json('user.id');

        User::findOrFail($id)->delete();
        $this->register($code, 'LeoPerez+otra@googlemail.com')
            ->assertUnprocessable()
            ->assertJsonPath('errors.referral_code.0', 'Este email ya usó un código de invitación.');

        // La invitación sigue contando para Ana.
        $this->assertSame(1, Referral::where('referrer_id', $ana->id)->count());
        $this->assertNull(Referral::where('referrer_id', $ana->id)->value('referred_id'));
    }

    public function test_sin_premium_pago_el_codigo_sirve_dos_veces_en_total(): void
    {
        $ana = $this->user();
        $code = $this->codeOf($ana);
        $this->register($code)->assertCreated();
        $this->register($code)->assertCreated();

        $this->register($code)->assertUnprocessable()->assertJsonPath('errors.referral_code.0', 'Ese código ya alcanzó su límite de invitaciones.');
        $this->getJson('/api/referrals/codes/'.$code)->assertUnprocessable();

        // Es de por vida: al año sigue sin servir. El premium de regalo no cuenta como pago.
        $this->travel(400)->days();
        $this->assertTrue(Subscription::where('user_id', $ana->id)->update(['plan_id' => 2, 'subscription_end_timestamp' => now()->addMonth()]) > 0);
        $this->register($code)->assertUnprocessable();
        $this->assertSame(2, PremiumGrant::where('user_id', $ana->id)->count());
    }

    public function test_la_prueba_gratis_de_google_play_no_cuenta_como_pago(): void
    {
        $prueba = $this->payer(type: 'trial');
        $this->assertSame('free', app(ReferralService::class)->plan($prueba));

        $code = $this->codeOf($prueba);
        $this->register($code)->assertCreated();

        // El mes espera a que termine la prueba (o a que empiece a pagar).
        $this->assertSame([], $this->google->deferred);
        $this->assertSame(1, PremiumGrant::where('user_id', $prueba->id)->whereNull('starts_at')->count());
    }

    public function test_plan_mensual_seis_por_anio_intercalados_con_los_meses_pagos(): void
    {
        $paga = $this->payer('mensual', days: 10);
        $token = 'tok-'.$paga->id;
        $code = $this->codeOf($paga);
        $this->actingAs($paga)->getJson('/api/referrals')->assertJsonPath('plan', 'monthly')->assertJsonPath('limit', 6)->assertJsonPath('limit_period', 'year');

        $this->register($code)->assertCreated();
        $this->register($code)->assertCreated();

        // El primero corre el cobro un mes ya; el segundo espera al próximo mes pago.
        $this->assertCount(1, $this->google->deferred);
        $end = Subscription::where('user_id', $paga->id)->value('subscription_end_timestamp');
        $this->assertEqualsWithDelta(now()->addDays(40)->timestamp, $end->timestamp, 5);
        $this->actingAs($paga)->getJson('/api/referrals')->assertJsonPath('pending_months', 1);
        $this->assertStringContainsString('un mes pago, un mes gratis', $this->actingAs($paga)->getJson('/api/notifications')->json('0.body'));

        // Durante el mes gratis no se aplica otro.
        $this->travel(20)->days();
        $this->artisan('subscriptions:sync')->assertSuccessful();
        $this->assertCount(1, $this->google->deferred);

        // Termina el mes gratis y Google cobra el siguiente: recién ahí se aplica el otro.
        $this->travel(20)->days();
        $this->google->subscriptions[$token] = new GooglePlaySubscription(state: 'SUBSCRIPTION_STATE_ACTIVE', productId: 'ophi_premium', expiresAt: CarbonImmutable::now()->addDays(30), obfuscatedAccountId: null, acknowledged: true, basePlanId: 'mensual', etag: 'e2');
        $this->artisan('subscriptions:sync')->assertSuccessful();
        $this->assertSame(1, Payment::where('user_id', $paga->id)->where('metadata->source', 'google_play_renewal')->count());
        $this->assertCount(2, $this->google->deferred);
        $end = Subscription::where('user_id', $paga->id)->value('subscription_end_timestamp');
        $this->assertEqualsWithDelta(now()->addDays(60)->timestamp, $end->timestamp, 5);
        $this->assertSame(0, PremiumGrant::where('user_id', $paga->id)->whereNull('starts_at')->count());

        // Seis por año.
        for ($i = 0; $i < 4; $i++) {
            $this->register($code)->assertCreated();
        }
        $this->register($code)->assertUnprocessable();
    }

    public function test_plan_anual_tres_meses_seguidos_antes_de_la_renovacion(): void
    {
        $paga = $this->payer('anual', days: 100);
        $code = $this->codeOf($paga);
        $this->actingAs($paga)->getJson('/api/referrals')->assertJsonPath('plan', 'annual')->assertJsonPath('limit', 3);

        for ($i = 0; $i < 3; $i++) {
            $this->register($code)->assertCreated();
        }
        $this->register($code)->assertUnprocessable();

        $this->assertCount(3, $this->google->deferred);
        $end = Subscription::where('user_id', $paga->id)->value('subscription_end_timestamp');
        $this->assertEqualsWithDelta(now()->addDays(190)->timestamp, $end->timestamp, 5);
        $this->assertStringContainsString('renovación anual se corre un mes', $this->actingAs($paga)->getJson('/api/notifications')->json('0.body'));
    }

    public function test_si_google_no_responde_el_mes_queda_pendiente_y_se_reintenta(): void
    {
        $paga = $this->payer('mensual');
        $this->google->deferFails = true;
        $this->register($this->codeOf($paga))->assertCreated();
        $this->assertSame(1, PremiumGrant::where('user_id', $paga->id)->whereNull('starts_at')->count());

        $this->google->deferFails = false;
        $this->artisan('subscriptions:sync')->assertSuccessful();
        $this->assertCount(1, $this->google->deferred);
        $this->assertNotNull(PremiumGrant::where('user_id', $paga->id)->value('deferred_at'));
    }

    public function test_si_deja_de_pagar_los_meses_pendientes_arrancan_como_regalo(): void
    {
        $paga = $this->payer('mensual');
        $code = $this->codeOf($paga);
        $this->register($code)->assertCreated();
        $this->register($code)->assertCreated();

        Subscription::where('user_id', $paga->id)->update(['plan_id' => 1, 'subscription_end_timestamp' => null]);
        $this->assertTrue($paga->fresh()->isPremium());
        $this->assertSame(0, PremiumGrant::where('user_id', $paga->id)->whereNull('starts_at')->count());
    }
}
