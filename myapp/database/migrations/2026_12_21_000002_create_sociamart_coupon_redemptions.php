<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per shared SociaMart coupon redeemed at the POS. The row holds SociaMart's answer, so checkout never calls the API and
 * never takes a discount from the browser. attempt_id is the server-made id of the cart (the session's checkout attempt); it is
 * unique, so a double submit or retry finds the same row. No coupon code is stored, only a hash to tell codes apart.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sociamart_coupon_redemptions')) {
            return;
        }

        Schema::create('sociamart_coupon_redemptions', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->char('redemption_id', 36)->unique(); // sent to SociaMart as the idempotency key
            $table->char('attempt_id', 36);
            $table->char('code_hash', 64);
            $table->string('discount_type', 10); // amount | percent
            $table->decimal('discount_value', 10, 2);
            $table->decimal('max_amount', 10, 2)->nullable();
            $table->string('label', 100)->nullable();
            $table->unsignedBigInteger('order_id')->nullable(); // set when a sale used it; one sale only
            $table->timestamps();

            $table->unique(['tenant_id', 'attempt_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sociamart_coupon_redemptions');
    }
};
