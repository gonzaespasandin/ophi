<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * Las apps nativas no usan la sesión por cookies de la web: mandan device_name
 * en el login, reciben un token de Sanctum y lo envían como Bearer.
 */
class MobileTokenAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // El login le asegura al usuario una suscripción al plan free con id 1.
        // El id va explícito: en MySQL el rollback de RefreshDatabase no
        // reinicia el autoincremental, así que un seeder daría 3, 5, 7...
        DB::table('plans')->insert([
            'id' => 1,
            'name' => 'free',
            'price_per_month' => 0,
            'price_per_year' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createUser(): User
    {
        return User::create([
            'name' => 'Lucía',
            'email' => 'lucia@ophi.test',
            'password' => Hash::make('ClaveSegura1'),
        ]);
    }

    public function test_el_login_con_device_name_devuelve_un_token(): void
    {
        $user = $this->createUser();

        $response = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'ClaveSegura1',
            'device_name' => 'Pixel 8',
        ]);

        $response->assertOk();
        $response->assertJsonPath('user.id', $user->id);
        $this->assertIsString($response->json('token'));
        $this->assertSame(1, $user->tokens()->count());
        $this->assertSame('Pixel 8', $user->tokens()->first()->name);
    }

    public function test_el_token_autentica_los_pedidos_a_la_api(): void
    {
        $user = $this->createUser();
        $token = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'ClaveSegura1',
            'device_name' => 'Pixel 8',
        ])->json('token');

        $this->withToken($token)
            ->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('id', $user->id);
    }

    public function test_rechaza_credenciales_incorrectas_sin_emitir_token(): void
    {
        $user = $this->createUser();

        $response = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'otra-clave',
            'device_name' => 'Pixel 8',
        ]);

        $response->assertStatus(401);
        $response->assertJsonMissingPath('token');
        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_rechaza_un_email_sin_cuenta(): void
    {
        $this->postJson('/api/login', [
            'email' => 'nadie@ophi.test',
            'password' => 'ClaveSegura1',
            'device_name' => 'Pixel 8',
        ])->assertStatus(401);
    }

    public function test_el_logout_revoca_solo_el_token_usado(): void
    {
        $user = $this->createUser();
        $telefono = $user->createToken('Pixel 8')->plainTextToken;
        $tablet = $user->createToken('Tablet')->plainTextToken;

        $this->withToken($telefono)->postJson('/api/logout')->assertNoContent();

        $this->assertSame(['Tablet'], $user->tokens()->pluck('name')->all());

        // El guard cachea el usuario entre pedidos del mismo test: se limpia para
        // que cada pedido resuelva su token de cero, como en producción.
        $this->app['auth']->forgetGuards();
        $this->withToken($telefono)->getJson('/api/user')->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->withToken($tablet)->getJson('/api/user')->assertOk();
    }

    public function test_el_login_de_la_web_sigue_sin_emitir_token(): void
    {
        $user = $this->createUser();

        // La PWA es un cliente "stateful" de Sanctum: el Referer de su dominio
        // (uno de sanctum.stateful) es lo que le da sesión al pedido.
        $spa = 'http://' . config('sanctum.stateful')[0];
        $response = $this->withHeader('Referer', $spa)->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'ClaveSegura1',
        ]);

        $response->assertOk();
        $response->assertJsonMissingPath('token');
        $this->assertSame(0, $user->tokens()->count());
        $this->assertAuthenticatedAs($user, 'web');
    }
}
