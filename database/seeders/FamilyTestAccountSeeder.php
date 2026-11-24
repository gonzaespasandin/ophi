<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\AuthService;
use App\Services\ReferralService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Una cuenta de prueba para vincular familias: se registra igual que desde la
 * app (plan gratuito, rol y perfil principal) y evita gluten y lactosa.
 * Se corre a mano: php artisan db:seed --class=FamilyTestAccountSeeder
 */
class FamilyTestAccountSeeder extends Seeder
{
    public const EMAIL = 'prueba@asd.asd';

    public function run(): void
    {
        if (User::where('email', self::EMAIL)->exists()) {
            $this->command?->info('La cuenta de prueba ya existe.');

            return;
        }

        $restrictions = DB::table('ingredients')->whereIn('name', ['Gluten', 'Lactosa'])->pluck('id')->all();
        $user = AuthService::register(['email' => self::EMAIL, 'password' => 'asd.asd', 'ingredients' => $restrictions], 'Prueba');
        $code = app(ReferralService::class)->codeFor($user);

        $this->command?->info('Cuenta de prueba creada. Código para vincular: '.ReferralService::display($code));
    }
}
