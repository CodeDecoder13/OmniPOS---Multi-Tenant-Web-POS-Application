<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Additive: when the plan/staff sync and the stock push last worked, next to the order pull's own numbers. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sociamart_order_cursors', function (Blueprint $table) {
            if (! Schema::hasColumn('sociamart_order_cursors', 'last_plan_sync_at')) {
                $table->timestamp('last_plan_sync_at')->nullable();
            }
            if (! Schema::hasColumn('sociamart_order_cursors', 'last_stock_push_at')) {
                $table->timestamp('last_stock_push_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('sociamart_order_cursors', function (Blueprint $table) {
            $table->dropColumn(['last_plan_sync_at', 'last_stock_push_at']);
        });
    }
};
