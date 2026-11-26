<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Grupos de personas de cada cuenta: el Hogar (uno por cuenta, no se borra),
 * grupos que quedan hasta borrarlos y eventos con fecha de fin. Al escanear
 * cuentan el perfil propio y las personas de los grupos activos; reemplaza a
 * "ocultar" un perfil: el Hogar arranca con los perfiles visibles que no
 * estaban ocultos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 60);
            // home: el Hogar; group: queda hasta borrarlo; event: vence en ends_at.
            $table->string('kind', 10)->default('group');
            $table->timestamp('ends_at')->nullable();
            // Se tiene en cuenta al escanear.
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['owner_id', 'kind']);
        });

        Schema::create('group_profile', function (Blueprint $table) {
            $table->foreignId('group_id')->constrained('groups')->cascadeOnDelete();
            $table->foreignId('profile_id')->constrained('profiles')->cascadeOnDelete();
            $table->primary(['group_id', 'profile_id']);
        });

        // El Hogar de cada cuenta que ya ve otros perfiles: todos menos el principal propio y los ocultos.
        $now = now();
        $visible = DB::table('profiles')->select('id', 'owner_id as user_id', 'is_main')
            ->whereNotNull('owner_id')
            ->get()
            ->map(fn ($p) => ['user_id' => (int) $p->user_id, 'profile_id' => (int) $p->id, 'own_main' => (bool) $p->is_main])
            ->concat(DB::table('profile_user')->get(['user_id', 'profile_id'])->map(fn ($p) => ['user_id' => (int) $p->user_id, 'profile_id' => (int) $p->profile_id, 'own_main' => false]));
        $hidden = Schema::hasTable('hidden_profiles')
            ? DB::table('hidden_profiles')->get()->map(fn ($h) => $h->user_id.'-'.$h->profile_id)->flip()
            : collect();

        foreach ($visible->reject(fn ($p) => $p['own_main'])->groupBy('user_id') as $userId => $rows) {
            $groupId = DB::table('groups')->insertGetId(['owner_id' => $userId, 'name' => 'Hogar', 'kind' => 'home', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            $members = $rows->reject(fn ($p) => $hidden->has($userId.'-'.$p['profile_id']))->pluck('profile_id')->unique();
            DB::table('group_profile')->insert($members->map(fn ($id) => ['group_id' => $groupId, 'profile_id' => $id])->values()->all());
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('group_profile');
        Schema::dropIfExists('groups');
    }
};
