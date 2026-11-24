<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El embudo de premium de las apps: se vio el aviso, se tocó, se compró. Sin
 * usuario: solo se cuentan los pasos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('metric_events', function (Blueprint $table) {
            $table->id();
            $table->string('name', 40);
            $table->string('reason', 30)->nullable();
            $table->string('period', 10)->nullable();
            $table->string('result', 20)->nullable();
            $table->string('platform', 10);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['name', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('metric_events');
    }
};
