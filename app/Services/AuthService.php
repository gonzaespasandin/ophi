<?php

namespace App\Services;

use App\Models\Profile;
use App\Models\Subscription;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use App\Models\User;
use Error;
use Laravel\Sanctum\PersonalAccessToken;

class AuthService
{
   static public function login(array $credentials)
    {
        if (!Auth::attempt($credentials)) {
            throw new \Exception('Las credenciales no coinciden');
        }

        return self::prepareAuthenticatedUser(auth()->user());
    }

    /**
     * Login de las apps nativas: no abre sesión ni usa cookies. Valida las
     * credenciales y emite un token de Sanctum que la app manda como Bearer.
     * Devuelve [usuario, token en texto plano]; el texto plano solo existe acá.
     */
    static public function loginWithToken(array $credentials, string $deviceName): array
    {
        $user = User::where('email', $credentials['email'])->first();

        if (!$user || !Hash::check($credentials['password'], $user->password)) {
            throw new \Exception('Las credenciales no coinciden');
        }

        $token = $user->createToken($deviceName)->plainTextToken;

        return [self::prepareAuthenticatedUser($user), $token];
    }

    /**
     * Lo que pasa después de validar credenciales, igual para la web y las apps:
     * asegura la suscripción y el rol, y carga las relaciones que espera el cliente.
     */
    static private function prepareAuthenticatedUser(User $user)
    {
        if (DB::getSchemaBuilder()->hasTable('subscriptions')) {
            Subscription::firstOrCreate(
                ['user_id' => $user->id],
                [
                    'plan_id' => 1,
                    'subscription_start_timestamp' => now(),
                    'subscription_end_timestamp' => null,
                    'auto_renovate' => false,
                ]
            );
        }

        if (DB::getSchemaBuilder()->hasTable('roles') && DB::getSchemaBuilder()->hasTable('role_user')) {
            $roleName = $user->role ?: 'user';
            $roleId = DB::table('roles')->where('name', $roleName)->value('id')
                ?: DB::table('roles')->where('name', 'user')->value('id');

            if ($roleId) {
                DB::table('role_user')->updateOrInsert([
                    'user_id' => $user->id,
                    'role_id' => $roleId,
                ]);
            }
        }

        $relations = [];
        if (DB::getSchemaBuilder()->hasTable('subscriptions')) {
            $relations[] = 'subscription.plan';
        }
        if (DB::getSchemaBuilder()->hasTable('roles') && DB::getSchemaBuilder()->hasTable('role_user')) {
            $relations[] = 'roles';
        }

        return $relations === [] ? $user : $user->load($relations);
    }

    static public function register(Array $data, String $name) 
    {
        $user = DB::transaction(function () use ($data, $name) {
            $user = new User();
            $user->name = $name;
            $user->email = trim($data['email']);
            $user->password = Hash::make($data['password']);
            $user->save();
            Subscription::create([
                'user_id' => $user->id,
                'plan_id' => 1,
                'subscription_start_timestamp' => now(),
                'subscription_end_timestamp' => null,
                'auto_renovate' => false,
            ]);

            if (DB::getSchemaBuilder()->hasTable('roles')) {
                $roleId = DB::table('roles')->where('name', 'user')->value('id');

                if ($roleId) {
                    DB::table('role_user')->updateOrInsert([
                        'user_id' => $user->id,
                        'role_id' => $roleId,
                    ]);
                }
            }

            $profile = Profile::create([
                'name' => $name,
                'owner_id' => $user->id,
                'user_id' => $user->id,
                'is_main' => true,
            ]);

            // Los ingredientes del wizard van dentro de la misma transacción: un
            // usuario con el perfil principal vacío no puede usar la app, así que
            // o se guarda todo o no se guarda nada.
            $profile->ingredients()->attach($data['ingredients'] ?? []);

            return $user;
        });

        Log::info('Usuario registrado', ['id' => $user->id, 'email' => $user->email]);

        return $user;
    }

    static public function logout(Request $request): void
    {
        // Una app nativa cierra sesión revocando el token con el que hizo el pedido.
        $token = $request->user('sanctum')?->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
            return;
        }

        Auth::guard('web')->logout();

        // Un pedido sin cookies (por ejemplo, una app con un token ya vencido)
        // no tiene sesión que invalidar.
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }
}
