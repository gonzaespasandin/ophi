<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Varias listas de compras por cuenta, cada una con su nombre. Lo que ya
 * tenía cada cuenta pasa a una lista "Lista de compras".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shopping_lists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 40);
            $table->timestamps();
            $table->index('owner_id');
        });

        Schema::table('shopping_list_items', function (Blueprint $table) {
            $table->foreignId('shopping_list_id')->nullable()->after('owner_id')->constrained('shopping_lists')->cascadeOnDelete();
        });

        $now = now();
        foreach (DB::table('shopping_list_items')->distinct()->pluck('owner_id') as $ownerId) {
            $listId = DB::table('shopping_lists')->insertGetId(['owner_id' => $ownerId, 'name' => 'Lista de compras', 'created_at' => $now, 'updated_at' => $now]);
            DB::table('shopping_list_items')->where('owner_id', $ownerId)->update(['shopping_list_id' => $listId]);
        }
    }

    public function down(): void
    {
        Schema::table('shopping_list_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('shopping_list_id');
        });
        Schema::dropIfExists('shopping_lists');
    }
};
