<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Productos que los usuarios cargan con fotos cuando escanean un código que
 * ophi no tiene. Quedan pendientes hasta que un administrador los revisa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('barcode', 32);
            $table->string('name', 255);
            $table->string('brand', 255);
            $table->string('ingredients_image', 255);
            $table->string('front_image', 255)->nullable();
            $table->json('ingredients')->nullable()->comment('Lo que leyó el OCR; null si falló');
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('review_note', 500)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['barcode', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_submissions');
    }
};
