<?php

namespace Tests\Feature\Notifications;

use App\Models\DeviceToken;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\Push\PushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Los avisos también van al teléfono por Firebase, para que lleguen con la app cerrada. */
class PushTest extends TestCase
{
    use RefreshDatabase;

    private string $credentials;

    protected function setUp(): void
    {
        parent::setUp();
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        $this->credentials = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($this->credentials, json_encode([
            'project_id' => 'ophi-test',
            'client_email' => 'push@ophi-test.iam.gserviceaccount.com',
            'private_key' => $pem,
        ]));
    }

    protected function tearDown(): void
    {
        @unlink($this->credentials);
        parent::tearDown();
    }

    private function enablePush(): void
    {
        config(['services.fcm.credentials' => $this->credentials]);
        $this->app->forgetInstance(PushService::class);
        $this->app->forgetInstance(NotificationService::class);
    }

    public function test_el_telefono_registra_su_token_y_pasa_a_la_ultima_cuenta(): void
    {
        $ana = User::factory()->create();
        $leo = User::factory()->create();

        $this->actingAs($ana)->postJson('/api/devices', ['token' => 'tok-1'])->assertOk();
        $this->actingAs($leo)->postJson('/api/devices', ['token' => 'tok-1'])->assertOk();

        $this->assertSame([$leo->id], DeviceToken::pluck('user_id')->all());
        $this->actingAs($leo)->deleteJson('/api/devices', ['token' => 'tok-1'])->assertOk();
        $this->assertSame(0, DeviceToken::count());
    }

    public function test_un_aviso_se_manda_a_los_telefonos_de_la_cuenta(): void
    {
        $this->enablePush();
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test']),
            'fcm.googleapis.com/*' => Http::response(['name' => 'projects/ophi-test/messages/1']),
        ]);
        $ana = User::factory()->create();
        DeviceToken::create(['user_id' => $ana->id, 'token' => 'tok-ana']);

        $notification = app(NotificationService::class)->send($ana->id, 'family_left', 'Leo salió de tu hogar', 'Ya no ves su perfil.');

        Http::assertSent(function (Request $request) use ($notification) {
            return $request->url() === 'https://fcm.googleapis.com/v1/projects/ophi-test/messages:send'
                && $request->hasHeader('Authorization', 'Bearer ya29.test')
                && $request['message']['token'] === 'tok-ana'
                && $request['message']['notification']['title'] === 'Leo salió de tu hogar'
                && $request['message']['data']['notification_id'] === (string) $notification->id
                && $request['message']['android']['notification']['channel_id'] === 'avisos';
        });
    }

    public function test_un_token_que_ya_no_existe_se_borra(): void
    {
        $this->enablePush();
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test']),
            'fcm.googleapis.com/*' => Http::response(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404),
        ]);
        $ana = User::factory()->create();
        DeviceToken::create(['user_id' => $ana->id, 'token' => 'tok-viejo']);

        app(NotificationService::class)->send($ana->id, 'link_accepted', 'Leo aceptó', 'Ya ves su perfil.');

        $this->assertSame(0, DeviceToken::count());
    }

    public function test_sin_firebase_configurado_no_se_manda_nada(): void
    {
        Http::fake();
        $ana = User::factory()->create();
        DeviceToken::create(['user_id' => $ana->id, 'token' => 'tok-ana']);

        app(NotificationService::class)->send($ana->id, 'link_accepted', 'Leo aceptó', 'Ya ves su perfil.');

        Http::assertNothingSent();
        $this->assertSame(1, $ana->appNotifications()->count());
    }
}
