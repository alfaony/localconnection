<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Log semua webhook masuk dari Duitku & Fonnte.
 * Setiap request selalu dicatat, apa pun hasil prosesnya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('provider', 30)->index();          // duitku, fonnte
            $table->string('event', 50)->nullable()->index(); // callback, message, message_status, device_status
            $table->uuid('company_id')->nullable()->index();
            $table->string('reference')->nullable()->index(); // merchantOrderId / message id / sender
            $table->string('result', 50)->nullable();         // processed, ignored, invalid_signature, error, ...
            $table->text('message')->nullable();
            $table->json('payload')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_logs');
    }
};
