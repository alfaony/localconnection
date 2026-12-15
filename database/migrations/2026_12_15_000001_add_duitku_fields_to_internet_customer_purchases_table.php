<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('internet_customer_purchases', function (Blueprint $table) {
            $table->string('duitku_merchant_order_id', 50)->nullable()->index();
            $table->string('duitku_reference')->nullable()->index();
            $table->text('duitku_payment_url')->nullable();
            $table->string('duitku_payment_code', 10)->nullable();
            $table->timestamp('duitku_paid_at')->nullable();
            $table->json('duitku_raw_response')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('internet_customer_purchases', function (Blueprint $table) {
            $table->dropIndex(['duitku_merchant_order_id']);
            $table->dropIndex(['duitku_reference']);
            $table->dropColumn([
                'duitku_merchant_order_id',
                'duitku_reference',
                'duitku_payment_url',
                'duitku_payment_code',
                'duitku_paid_at',
                'duitku_raw_response',
            ]);
        });
    }
};
