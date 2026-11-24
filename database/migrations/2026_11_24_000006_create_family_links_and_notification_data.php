<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vincular cuentas: quien agrega a una persona con cuenta le pide permiso; al
 * aceptar, ve el perfil de esa persona. Y los avisos pasan a llevar datos
 * (por ejemplo, la solicitud a aceptar o rechazar).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('family_link_requests', function (Blueprint $table) {
            $table->id();
            // Quien quiere ver el perfil de la otra cuenta.
            $table->foreignId('requester_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('target_id')->constrained('users')->cascadeOnDelete();
            $table->enum('status', ['pending', 'accepted', 'rejected'])->default('pending');
            $table->string('via', 12)->default('code');
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();
            $table->index(['target_id', 'status']);
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->json('data')->nullable()->after('body');
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropColumn('data');
        });
        Schema::dropIfExists('family_link_requests');
    }
};
