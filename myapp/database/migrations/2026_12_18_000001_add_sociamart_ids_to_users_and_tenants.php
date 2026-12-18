<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'sociamart_user_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('sociamart_user_id')->nullable()->unique();
            });
        }

        if (! Schema::hasColumn('tenants', 'sociamart_seller_id')) {
            Schema::table('tenants', function (Blueprint $table) {
                $table->string('sociamart_seller_id')->nullable()->unique();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'sociamart_user_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropUnique(['sociamart_user_id']);
                $table->dropColumn('sociamart_user_id');
            });
        }

        if (Schema::hasColumn('tenants', 'sociamart_seller_id')) {
            Schema::table('tenants', function (Blueprint $table) {
                $table->dropUnique(['sociamart_seller_id']);
                $table->dropColumn('sociamart_seller_id');
            });
        }
    }
};
