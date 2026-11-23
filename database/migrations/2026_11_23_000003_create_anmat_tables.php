<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Datos públicos de ANMAT: el Listado Integrado de alimentos libres de gluten
 * y los retiros de alimentos del mercado. Se cruzan con los productos por RNPA.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('anmat_gluten_free_products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('anmat_id')->unique();
            $table->string('rnpa', 255);
            $table->string('rnpa_key', 40)->index()->comment('Solo dígitos, sin ceros adelante');
            $table->text('brand')->nullable();
            $table->text('fantasy_name')->nullable();
            $table->text('denomination')->nullable();
            $table->string('product_type', 500)->nullable();
            $table->string('status', 60);
            $table->timestamp('seen_at')->nullable()->comment('Última importación en la que figuraba');
            $table->timestamps();
        });

        Schema::create('anmat_recalls', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('anmat_id')->unique();
            $table->string('niur', 40)->nullable();
            $table->json('brands');
            $table->json('denominations');
            $table->json('rnpas');
            $table->text('lots')->nullable();
            $table->string('company', 255)->nullable();
            $table->string('reason', 255)->nullable();
            $table->string('status', 60);
            $table->string('url', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('anmat_recall_rnpas', function (Blueprint $table) {
            $table->foreignId('anmat_recall_id')->constrained()->cascadeOnDelete();
            $table->string('rnpa_key', 40)->index();
            $table->primary(['anmat_recall_id', 'rnpa_key']);
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->string('kind', 40)->nullable()->after('id');
            $table->foreignId('product_id')->nullable()->after('kind')->constrained()->nullOnDelete();
            $table->foreignId('anmat_recall_id')->nullable()->after('product_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropConstrainedForeignId('anmat_recall_id');
            $table->dropConstrainedForeignId('product_id');
            $table->dropColumn('kind');
        });
        Schema::dropIfExists('anmat_recall_rnpas');
        Schema::dropIfExists('anmat_recalls');
        Schema::dropIfExists('anmat_gluten_free_products');
    }
};
