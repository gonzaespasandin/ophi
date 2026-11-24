<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Solicitudes de vínculo que se reenvían (hasta 3 veces, con 24 horas entre
 * una y otra) o se cancelan, y perfiles que cada cuenta oculta para que no
 * cuenten al escanear.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('family_link_requests', function (Blueprint $table) {
            $table->unsignedTinyInteger('resend_count')->default(0)->after('via');
            $table->timestamp('last_sent_at')->nullable()->after('resend_count');
        });
        DB::statement("ALTER TABLE family_link_requests MODIFY status ENUM('pending', 'accepted', 'rejected', 'cancelled') NOT NULL DEFAULT 'pending'");

        // Ocultar es de cada cuenta: quien oculta a alguien no se lo oculta a los demás.
        Schema::create('hidden_profiles', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('profile_id')->constrained('profiles')->cascadeOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->primary(['user_id', 'profile_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hidden_profiles');
        DB::table('family_link_requests')->where('status', 'cancelled')->update(['status' => 'rejected']);
        DB::statement("ALTER TABLE family_link_requests MODIFY status ENUM('pending', 'accepted', 'rejected') NOT NULL DEFAULT 'pending'");
        Schema::table('family_link_requests', function (Blueprint $table) {
            $table->dropColumn(['resend_count', 'last_sent_at']);
        });
    }
};
