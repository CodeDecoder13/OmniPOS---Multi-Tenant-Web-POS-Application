<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Products whose online-branch count changed and still has to be pushed to SociaMart. One row per product, so adding is atomic. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sociamart_dirty_products')) {
            Schema::create('sociamart_dirty_products', function (Blueprint $table) {
                $table->string('tenant_id');
                $table->unsignedBigInteger('product_id');
                $table->timestamp('created_at')->nullable();
                $table->primary(['tenant_id', 'product_id']);
                $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sociamart_dirty_products');
    }
};
