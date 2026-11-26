<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan hogar: quien lo paga elige hasta 3 cuentas de su grupo Hogar que tienen
 * premium por él. Si una sale del Hogar (o se desvincula) pierde el lugar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('household_seats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payer_id')->constrained('users')->cascadeOnDelete();
            // Una cuenta ocupa un solo lugar, en un solo plan hogar.
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('household_seats');
    }
};
