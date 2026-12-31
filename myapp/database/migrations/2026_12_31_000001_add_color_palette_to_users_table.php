<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** SMART-63: each POS user's chosen colour palette. Existing and new users start on SociaMart Green. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'color_palette')) {
            Schema::table('users', fn (Blueprint $table) => $table->string('color_palette', 20)->default('green'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'color_palette')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('color_palette'));
        }
    }
};
