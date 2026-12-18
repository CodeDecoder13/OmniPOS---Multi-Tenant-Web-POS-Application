<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Written only by SociaMart POS; SociaMart reads it. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sociamart_links')) {
            Schema::create('sociamart_links', function (Blueprint $table) {
                $table->id();
                $table->string('tenant_id')->unique();
                $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
                $table->string('sociamart_seller_id')->unique();
                // The branch whose stock is sold online.
                $table->foreignId('online_branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->boolean('sync_enabled')->default(false);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('sociamart_item_links')) {
            Schema::create('sociamart_item_links', function (Blueprint $table) {
                $table->id();
                $table->string('tenant_id');
                $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
                $table->string('sociamart_variant_id')->unique();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->timestamps();

                $table->index(['tenant_id', 'product_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sociamart_item_links');
        Schema::dropIfExists('sociamart_links');
    }
};
