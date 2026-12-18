<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Idempotency records for the SociaMart stock API. Failed attempts are never stored (a retry can succeed after restock). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('stock_deductions')) {
            Schema::create('stock_deductions', function (Blueprint $table) {
                $table->id();
                $table->string('tenant_id');
                $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
                $table->string('order_number', 100);
                $table->char('request_hash', 64);
                $table->string('status', 20)->default('completed');
                $table->unsignedBigInteger('branch_id');
                $table->json('result')->nullable(); // {items: [{variant_id, product_id, quantity}]}
                $table->timestamps();

                $table->unique(['tenant_id', 'order_number']);
            });
        }

        if (! Schema::hasTable('stock_restocks')) {
            Schema::create('stock_restocks', function (Blueprint $table) {
                $table->id();
                $table->string('tenant_id');
                $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
                $table->foreignId('stock_deduction_id')->constrained('stock_deductions')->cascadeOnDelete();
                $table->string('restock_key', 100); // client restock_id, or "cancel" for a full cancel
                $table->char('request_hash', 64);
                $table->json('result')->nullable();
                $table->timestamps();

                $table->unique(['stock_deduction_id', 'restock_key']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_restocks');
        Schema::dropIfExists('stock_deductions');
    }
};
