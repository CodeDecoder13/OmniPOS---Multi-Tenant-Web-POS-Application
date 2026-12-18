<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Where the order pull stopped for each linked store, plus health numbers for the later operations job. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sociamart_order_cursors')) {
            Schema::create('sociamart_order_cursors', function (Blueprint $table) {
                $table->id();
                $table->string('tenant_id')->unique();
                $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
                $table->string('cursor')->nullable();
                $table->timestamp('last_success_at')->nullable();
                $table->timestamp('last_error_at')->nullable();
                $table->unsignedInteger('failure_count')->default(0);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sociamart_order_cursors');
    }
};
