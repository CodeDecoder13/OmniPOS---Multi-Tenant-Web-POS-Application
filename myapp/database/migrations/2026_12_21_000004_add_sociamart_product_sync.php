<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Product import from the SociaMart catalog: what each link looked like at the last sync, and sync on by default
 * for stores that are already linked (owners can still switch it off afterwards; this runs once).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sociamart_item_links', function (Blueprint $table) {
            $table->string('sociamart_product_id')->nullable();
            $table->string('variant_label')->nullable();
            $table->string('variant_sku')->nullable();
            // Set only for products the sync created, so a store's own product is never rewritten.
            $table->string('synced_name')->nullable();
            $table->decimal('synced_price', 10, 2)->nullable();
            // No count known yet: do not push this product's 0 to the SociaMart storefront.
            $table->boolean('awaiting_stock')->default(false);
        });

        Schema::table('sociamart_order_cursors', function (Blueprint $table) {
            $table->timestamp('last_product_sync_at')->nullable();
            $table->unsignedInteger('products_skipped')->default(0);
        });

        DB::table('sociamart_links')->where('sync_enabled', false)->update(['sync_enabled' => true, 'updated_at' => now()]);
        DB::table('sociamart_links')->whereNull('online_branch_id')->update(['online_branch_id' => DB::raw(
            '(select min(id) from branches where branches.tenant_id = sociamart_links.tenant_id and branches.is_active)'
        )]);
    }

    public function down(): void
    {
        Schema::table('sociamart_item_links', fn (Blueprint $table) => $table->dropColumn(
            ['sociamart_product_id', 'variant_label', 'variant_sku', 'synced_name', 'synced_price', 'awaiting_stock']
        ));
        Schema::table('sociamart_order_cursors', fn (Blueprint $table) => $table->dropColumn(['last_product_sync_at', 'products_skipped']));
    }
};
