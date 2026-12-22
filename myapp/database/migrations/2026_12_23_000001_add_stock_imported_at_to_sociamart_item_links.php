<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When SociaMart's stock count was copied into a product. Orders placed before that moment are already inside the
 * count, so replaying them must never take stock again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sociamart_item_links', function (Blueprint $table) {
            $table->timestamp('stock_imported_at')->nullable();
        });

        // Links that already imported a count: use the time of the "Stock imported from SociaMart" entry in the stock history.
        DB::statement(<<<'SQL'
            update sociamart_item_links set stock_imported_at = (
                select min(a.created_at) from inventory_adjustments a join inventory i on i.id = a.inventory_id
                where i.product_id = sociamart_item_links.product_id and a.reason = 'Stock imported from SociaMart'
            ) where awaiting_stock = false
        SQL);
        // Imported with a count of 0 (no history entry): the link's last update is when it stopped waiting for a count.
        DB::table('sociamart_item_links')->where('awaiting_stock', false)->whereNull('stock_imported_at')->whereNotNull('synced_name')
            ->update(['stock_imported_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('sociamart_item_links', fn (Blueprint $table) => $table->dropColumn('stock_imported_at'));
    }
};
