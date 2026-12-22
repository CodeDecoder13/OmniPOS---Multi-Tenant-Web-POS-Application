<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sociamart_order_cursors', function (Blueprint $table) {
            $table->unsignedSmallInteger('backfill_stage')->default(0); // 0 not done, 1 replayed without buyers/totals, 2 replayed with them
            $table->boolean('backfill_running')->default(false);
            $table->boolean('backfill_rich')->default(false);
            $table->timestamp('backfill_at')->nullable();
            $table->string('backfill_ceiling')->nullable(); // feed position the store had already applied to stock when the replay began
        });
    }

    public function down(): void
    {
        Schema::table('sociamart_order_cursors', function (Blueprint $table) {
            $table->dropColumn(['backfill_stage', 'backfill_running', 'backfill_rich', 'backfill_at', 'backfill_ceiling']);
        });
    }
};
