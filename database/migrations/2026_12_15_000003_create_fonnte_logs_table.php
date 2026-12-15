<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Log pesan WhatsApp yang dikirim / diterima via Fonnte.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fonnte_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id')->nullable()->index();
            $table->string('direction', 10)->default('outbound')->index(); // outbound, inbound
            $table->string('source')->nullable()->index();                  // blast, payment_duitku, manual, webhook, ...
            $table->string('source_id')->nullable()->index();
            $table->string('device')->nullable();
            $table->string('phone')->index();
            $table->text('message')->nullable();
            $table->string('message_id')->nullable()->index();             // id dari Fonnte (untuk webhook status)
            $table->string('status')->default('pending');                   // pending, success, failed, sent, delivered, read, received
            $table->string('state')->nullable();
            $table->json('response')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fonnte_logs');
    }
};
