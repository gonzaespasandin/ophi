<?php

namespace Tests\Feature\Subscription;

use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use App\Services\GooglePlay\GooglePlayClient;
use App\Services\GooglePlay\GooglePlayException;
use App\Services\GooglePlay\GooglePlayPurchaseService;
use App\Services\GooglePlay\GooglePlaySubscription;
use App\Services\GooglePlay\HttpGooglePlayClient;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * La app Android compra premium en Google Play y manda el token acá. El
 * backend solo activa premium con lo que confirma Google, nunca con lo que
 * dice la app.
 */
class GooglePlaySubscriptionTest extends TestCase
{
    use RefreshDatabase;

    private FakeGooglePlayClient $google;

    protected function setUp(): void
    {
        parent::setUp();

        // Ids explícitos: en MySQL el rollback no reinicia el autoincremental.
        DB::table('plans')->insert([
            ['id' => 1, 'name' => 'free', 'price_per_month' => 0, 'price_per_year' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'premium', 'price_per_month' => 4999, 'price_per_year' => 59988, 'created_at' => now(), 'updated_at' => now()],
        ]);
        config(['services.google_play.premium_product_id' => 'ophi_premium']);

        $this->google = new FakeGooglePlayClient();
        $this->app->instance(GooglePlayClient::class, $this->google);
    }

    private function user(): User
    {
        $user = User::factory()->create();
        Subscription::create(['user_id' => $user->id, 'plan_id' => 1]);

        return $user;
    }

    private function active(User $user, array $overrides = []): GooglePlaySubscription
    {
        return new GooglePlaySubscription(
            state: $overrides['state'] ?? 'SUBSCRIPTION_STATE_ACTIVE',
            productId: $overrides['productId'] ?? 'ophi_premium',
            expiresAt: CarbonImmutable::parse('2026-12-22T10:00:00Z'),
            obfuscatedAccountId: $overrides['account'] ?? GooglePlayPurchaseService::accountIdFor($user),
            acknowledged: $overrides['acknowledged'] ?? false,
            offerId: $overrides['offerId'] ?? null,
            basePlanId: $overrides['basePlanId'] ?? 'mensual',
        );
    }

    private function confirm(string $token = 'token-1', string $product = 'ophi_premium')
    {
        return $this->postJson('/api/subscription/google-play', ['product_id' => $product, 'purchase_token' => $token]);
    }

    public function test_una_compra_verificada_activa_premium_hasta_el_vencimiento_de_google(): void
    {
        $user = $this->user();
        Sanctum::actingAs($user);
        $this->google->subscriptions['token-1'] = $this->active($user);

        $this->confirm()->assertOk()->assertJsonPath('subscription.plan_id', 2);

        $subscription = $user->subscription()->first();
        $this->assertSame(2, $subscription->plan_id);
        $this->assertSame('2026-12-22 10:00:00', $subscription->subscription_end_timestamp->utc()->format('Y-m-d H:i:s'));
        $this->assertTrue((bool) $subscription->auto_renovate);
        $this->assertSame(['ophi_premium:token-1'], $this->google->acknowledged);
        $this->assertSame('google_play', Payment::first()->method);
    }

    public function test_la_prueba_gratis_activa_premium_sin_registrar_un_cobro(): void
    {
        $user = $this->user();
        Sanctum::actingAs($user);
        $this->google->subscriptions['token-1'] = $this->active($user, ['offerId' => 'prueba-gratis']);

        $this->confirm()->assertOk()->assertJsonPath('subscription.plan_id', 2);

        $payment = Payment::first();
        $this->assertSame('trial', $payment->type);
        $this->assertEquals(0, $payment->amount);
        $this->assertSame('prueba-gratis', $payment->metadata['offer_id']);
    }

    public function test_el_plan_anual_registra_el_precio_anual(): void
    {
        $user = $this->user();
        $this->google->subscriptions['token-1'] = $this->active($user, ['basePlanId' => 'anual']);

        $this->actingAs($user)->postJson('/api/subscription/google-play', ['product_id' => 'ophi_premium', 'purchase_token' => 'token-1'])->assertOk();

        $payment = Payment::where('user_id', $user->id)->firstOrFail();
        $this->assertEquals(59988, $payment->amount);
        $this->assertSame('anual', $payment->metadata['base_plan_id']);
    }

    public function test_lee_la_oferta_de_la_respuesta_de_google(): void
    {
        $subscription = GooglePlaySubscription::fromApi([
            'subscriptionState' => 'SUBSCRIPTION_STATE_ACTIVE',
            'lineItems' => [['productId' => 'ophi_premium', 'expiryTime' => '2026-12-01T00:00:00Z', 'offerDetails' => ['basePlanId' => 'mensual', 'offerId' => 'otra', 'offerTags' => ['trial']]]],
        ]);

        $this->assertSame('otra', $subscription->offerId);
        $this->assertSame('mensual', $subscription->basePlanId);
        $this->assertTrue($subscription->isTrial('prueba-gratis'));
    }

    public function test_confirmar_dos_veces_la_misma_compra_no_duplica_el_pago(): void
    {
        $user = $this->user();
        Sanctum::actingAs($user);
        $this->google->subscriptions['token-1'] = $this->active($user, ['acknowledged' => true]);

        $this->confirm()->assertOk();
        $this->confirm()->assertOk();

        $this->assertSame(1, Payment::count());
        $this->assertSame([], $this->google->acknowledged);
    }

    public function test_una_compra_de_otra_cuenta_se_rechaza(): void
    {
        $user = $this->user();
        Sanctum::actingAs($user);
        $this->google->subscriptions['token-1'] = $this->active($user, ['account' => hash('sha256', 'ophi-user-999')]);

        $this->confirm()->assertStatus(422);
        $this->assertSame(1, $user->subscription()->first()->plan_id);
    }

    public function test_un_token_usado_por_otro_usuario_no_se_reutiliza(): void
    {
        $first = $this->user();
        Sanctum::actingAs($first);
        $this->google->subscriptions['token-1'] = $this->active($first);
        $this->confirm()->assertOk();

        $second = $this->user();
        Sanctum::actingAs($second);
        $this->google->subscriptions['token-1'] = $this->active($second);

        $this->confirm()->assertStatus(409);
        $this->assertSame(1, $second->subscription()->first()->plan_id);
    }

    public function test_una_suscripcion_vencida_o_de_otro_producto_no_activa_nada(): void
    {
        $user = $this->user();
        Sanctum::actingAs($user);
        $this->google->subscriptions['token-1'] = $this->active($user, ['state' => 'SUBSCRIPTION_STATE_EXPIRED']);
        $this->confirm()->assertStatus(422);

        $this->confirm('token-1', 'otro_producto')->assertStatus(422);
        $this->assertSame(0, Payment::count());
    }

    public function test_si_google_no_responde_se_avisa_sin_activar(): void
    {
        $user = $this->user();
        Sanctum::actingAs($user);

        $this->confirm('desconocido')->assertStatus(502);
        $this->assertSame(1, $user->subscription()->first()->plan_id);
    }

    public function test_el_cliente_http_firma_con_la_cuenta_de_servicio_y_lee_la_respuesta_de_google(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $privateKey);
        $path = tempnam(sys_get_temp_dir(), 'sa');
        file_put_contents($path, json_encode(['client_email' => 'ophi@proyecto.iam.gserviceaccount.com', 'private_key' => $privateKey]));
        Cache::flush();

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.token', 'expires_in' => 3600]),
            'androidpublisher.googleapis.com/*' => Http::response([
                'subscriptionState' => 'SUBSCRIPTION_STATE_ACTIVE',
                'acknowledgementState' => 'ACKNOWLEDGEMENT_STATE_PENDING',
                'lineItems' => [['productId' => 'ophi_premium', 'expiryTime' => '2026-12-22T10:00:00Z']],
                'externalAccountIdentifiers' => ['obfuscatedExternalAccountId' => 'abc'],
            ]),
        ]);

        $subscription = (new HttpGooglePlayClient('com.ophi.app', $path))->subscription('tok/en');
        unlink($path);

        $this->assertTrue($subscription->grantsAccess());
        $this->assertSame('ophi_premium', $subscription->productId);
        $this->assertSame('abc', $subscription->obfuscatedAccountId);
        $this->assertFalse($subscription->acknowledged);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/applications/com.ophi.app/purchases/subscriptionsv2/tokens/tok%2Fen')
            && $request->hasHeader('Authorization', 'Bearer ya29.token'));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'oauth2.googleapis.com/token')
            && count(explode('.', $request['assertion'])) === 3);
    }
}

/** Google Play de mentira: responde lo que cada test le carga. */
class FakeGooglePlayClient implements GooglePlayClient
{
    /** @var array<string, GooglePlaySubscription> */
    public array $subscriptions = [];

    public array $acknowledged = [];

    public function subscription(string $purchaseToken): GooglePlaySubscription
    {
        return $this->subscriptions[$purchaseToken] ?? throw new GooglePlayException('Token desconocido');
    }

    public function acknowledge(string $productId, string $purchaseToken): void
    {
        $this->acknowledged[] = $productId.':'.$purchaseToken;
    }
}
