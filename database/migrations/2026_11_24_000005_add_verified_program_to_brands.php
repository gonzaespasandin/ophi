<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marcas verificadas: la marca confirma sus envases y su información de
 * alérgenos; a cambio tiene sello, página propia y estadísticas agregadas.
 * Solo una marca verificada puede patrocinar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('brands', function (Blueprint $table) {
            $table->timestamp('verified_at')->nullable()->after('name');
            $table->text('description')->nullable()->after('verified_at');
            $table->string('website', 255)->nullable()->after('description');
            // Lo que la marca declara sobre alérgenos y plantas compartidas.
            $table->text('allergen_policy')->nullable()->after('website');
            // Solo para el equipo de ophi.
            $table->string('contact_email', 255)->nullable()->after('allergen_policy');
            $table->timestamp('sponsored_until')->nullable()->after('contact_email');
        });
    }

    public function down(): void
    {
        Schema::table('brands', function (Blueprint $table) {
            $table->dropColumn(['verified_at', 'description', 'website', 'allergen_policy', 'contact_email', 'sponsored_until']);
        });
    }
};
