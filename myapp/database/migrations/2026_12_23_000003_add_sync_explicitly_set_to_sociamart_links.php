<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Records that an owner (or the sociamart:link-store command) has chosen a store's sync setting, so no migration or
 * automatic enabling ever overrides it. 2026_12_21_000004 switched sync on for every linked store, including ones an
 * owner had turned off, and kept no record. A link that is off today was therefore switched off on purpose after that
 * migration, so those rows are marked as an explicit choice. Links that are on stay unmarked (new stores default on).
 * sync_enabled_backup keeps a copy of sync_enabled as it was when this ran; the column stays after a rollback.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('sociamart_links', 'sync_enabled_backup')) {
            Schema::table('sociamart_links', fn (Blueprint $table) => $table->boolean('sync_enabled_backup')->nullable());
            DB::table('sociamart_links')->update(['sync_enabled_backup' => DB::raw('sync_enabled')]);
        }

        if (! Schema::hasColumn('sociamart_links', 'sync_explicitly_set')) {
            Schema::table('sociamart_links', fn (Blueprint $table) => $table->boolean('sync_explicitly_set')->default(false));
        }

        DB::table('sociamart_links')->where('sync_enabled', false)->update(['sync_explicitly_set' => true]);
    }

    public function down(): void
    {
        // Only the flag goes; the backup column is kept as a record and is skipped when this runs again.
        if (Schema::hasColumn('sociamart_links', 'sync_explicitly_set')) {
            Schema::table('sociamart_links', fn (Blueprint $table) => $table->dropColumn('sync_explicitly_set'));
        }
    }
};
