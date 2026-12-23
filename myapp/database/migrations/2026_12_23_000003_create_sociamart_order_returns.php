<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sociamart_order_returns')) {
            Schema::create('sociamart_order_returns', function (Blueprint $table) {
                $table->id();
                $table->string('tenant_id');
                $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
                $table->string('order_number', 100);
                $table->string('return_id', 255);
                $table->decimal('amount', 12, 2)->nullable(); // null = imported from an old order note, amount unknown
                $table->json('lines')->nullable(); // variant_id => quantity returned; null = whole order or unknown
                $table->timestamps();
                $table->unique(['tenant_id', 'order_number', 'return_id']);
            });
        }

        // Returns already applied were remembered only as "[return <id>]" in the order note: carry them over once,
        // so a replay after this change still cannot refund them a second time. The notes themselves are left as they are.
        DB::table('orders')->where('channel', 'sociamart')->where('notes', 'like', '%[return %')->orderBy('id')->each(function ($order) {
            if (preg_match_all('/\[return ([^\]]+)\]/', (string) $order->notes, $m)) {
                foreach (array_unique($m[1]) as $returnId) {
                    DB::table('sociamart_order_returns')->insertOrIgnore([
                        'tenant_id' => $order->tenant_id, 'order_number' => $order->order_number, 'return_id' => $returnId,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        // Intentionally empty: this table is the record of refunds already applied and must not be dropped by a rollback.
    }
};
