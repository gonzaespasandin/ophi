<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Las suscripciones de la app Android se cobran con Google Play. */
return new class extends Migration
{
    public function up(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE payments MODIFY method ENUM('visa', 'mastercard', 'mercadopago', 'manual', 'unknown', 'google_play') NOT NULL DEFAULT 'unknown'");
        }
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::table('payments')->where('method', 'google_play')->update(['method' => 'unknown']);
            DB::statement("ALTER TABLE payments MODIFY method ENUM('visa', 'mastercard', 'mercadopago', 'manual', 'unknown') NOT NULL DEFAULT 'unknown'");
        }
    }
};
