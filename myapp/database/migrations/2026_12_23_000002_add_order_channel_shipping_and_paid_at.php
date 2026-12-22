<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'channel')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->string('channel', 30)->nullable()->after('order_type'); // null = sold in the store; 'sociamart' = online order
                $table->decimal('shipping_amount', 12, 2)->default(0)->after('tax_amount');
            });
        }

        if (! Schema::hasColumn('payments', 'paid_at')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->timestamp('paid_at')->nullable()->after('change_amount');
            });
            // Till payments were taken the moment they were recorded.
            DB::table('payments')->where('status', 'completed')->update(['paid_at' => DB::raw('created_at')]);
        }

        // Orders mirrored from SociaMart so far are recognisable by their note; label them so the badge shows.
        DB::table('orders')->whereNull('channel')->where('notes', 'like', 'SociaMart online order%')->update(['channel' => 'sociamart']);
    }

    public function down(): void
    {
        // Intentionally empty: these columns hold data that cannot be rebuilt, so a rollback must not drop them.
    }
};
