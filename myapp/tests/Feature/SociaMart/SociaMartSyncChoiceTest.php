<?php

namespace Tests\Feature\SociaMart;

use App\Models\SociamartLink;
use App\Models\Tenant;
use App\Models\User;
use App\Services\SociaMart\LinkSociaMartStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** An owner's choice to keep SociaMart sync off survives migrations; new linked stores still default to on. */
class SociaMartSyncChoiceTest extends TestCase
{
    use RefreshDatabase;

    private const SYNC_MIGRATION = 'database/migrations/2026_12_21_000004_add_sociamart_product_sync.php';

    private const FLAG_MIGRATION = 'database/migrations/2026_12_23_000003_add_sync_explicitly_set_to_sociamart_links.php';

    private function tenant(string $slug): Tenant
    {
        return Tenant::create(['id' => $slug, 'name' => 'Shop '.$slug, 'slug' => $slug, 'business_type' => 'retail', 'owner_id' => User::factory()->create()->id, 'sociamart_seller_id' => 'seller-'.$slug]);
    }

    private function migration(string $path): object
    {
        return require base_path($path);
    }

    /** Runs the Dec 21 migration again, the way a replay or a rollback and re-run would. */
    private function replaySyncMigration(): void
    {
        $migration = $this->migration(self::SYNC_MIGRATION);
        $migration->down();
        $migration->up();
    }

    public function test_an_owner_who_turned_sync_off_keeps_it_off_after_the_sync_migration_runs_again(): void
    {
        $tenant = $this->tenant('off');
        SociamartLink::create(['tenant_id' => $tenant->id, 'sociamart_seller_id' => 'seller-off', 'sync_enabled' => true]);

        app(LinkSociaMartStore::class)->handle($tenant, null, false); // the owner switches it off

        $link = SociamartLink::first();
        $this->assertFalse($link->sync_enabled);
        $this->assertTrue($link->sync_explicitly_set);

        $this->replaySyncMigration();

        $this->assertFalse($link->fresh()->sync_enabled);
        $this->assertTrue($link->fresh()->sync_explicitly_set);
    }

    public function test_a_link_nobody_chose_is_still_switched_on_by_the_sync_migration(): void
    {
        $tenant = $this->tenant('plain');
        SociamartLink::create(['tenant_id' => $tenant->id, 'sociamart_seller_id' => 'seller-plain']); // default: off, never chosen

        $this->assertFalse(SociamartLink::first()->sync_explicitly_set);
        $this->replaySyncMigration();

        $this->assertTrue(SociamartLink::first()->sync_enabled);
    }

    public function test_the_owner_choosing_on_is_recorded_too_and_a_new_linked_store_defaults_to_on_unmarked(): void
    {
        $owned = $this->tenant('on');
        SociamartLink::create(['tenant_id' => $owned->id, 'sociamart_seller_id' => 'seller-on']);
        app(LinkSociaMartStore::class)->handle($owned, null, true);
        $this->assertTrue(SociamartLink::first()->sync_explicitly_set);

        $new = $this->tenant('new');
        $created = SociamartLink::create(['tenant_id' => $new->id, 'sociamart_seller_id' => 'seller-new', 'sync_enabled' => true]); // what provisioning does
        $this->assertTrue($created->fresh()->sync_enabled);
        $this->assertFalse($created->fresh()->sync_explicitly_set);
    }

    public function test_the_flag_migration_marks_links_that_are_off_and_leaves_links_that_are_on(): void
    {
        $flag = $this->migration(self::FLAG_MIGRATION);
        $flag->down(); // back to the state before the flag existed
        $this->assertFalse(Schema::hasColumn('sociamart_links', 'sync_explicitly_set'));

        $off = SociamartLink::create(['tenant_id' => $this->tenant('a')->id, 'sociamart_seller_id' => 'seller-a', 'sync_enabled' => false]);
        $on = SociamartLink::create(['tenant_id' => $this->tenant('b')->id, 'sociamart_seller_id' => 'seller-b', 'sync_enabled' => true]);

        $flag->up();

        $this->assertTrue((bool) $off->fresh()->sync_explicitly_set);
        $this->assertFalse((bool) $on->fresh()->sync_explicitly_set);
        $this->assertTrue(Schema::hasColumn('sociamart_links', 'sync_enabled_backup'));
        $flag->up(); // running it twice changes nothing and does not fail
        $this->assertFalse((bool) $on->fresh()->sync_explicitly_set);
    }

    public function test_rolling_back_the_sync_migration_never_switches_a_store_on_and_keeps_the_backup_column(): void
    {
        $off = SociamartLink::create(['tenant_id' => $this->tenant('c')->id, 'sociamart_seller_id' => 'seller-c', 'sync_enabled' => false, 'sync_explicitly_set' => true]);

        $this->migration(self::SYNC_MIGRATION)->down();

        $this->assertFalse($off->fresh()->sync_enabled);
        $this->assertTrue(Schema::hasColumn('sociamart_links', 'sync_enabled_backup'));

        $this->migration(self::FLAG_MIGRATION)->down();
        $this->assertFalse(Schema::hasColumn('sociamart_links', 'sync_explicitly_set'));
        $this->assertTrue(Schema::hasColumn('sociamart_links', 'sync_enabled_backup'));
    }

    public function test_the_backup_column_restores_what_a_link_had_before_the_sync_migration_on_rollback(): void
    {
        $link = SociamartLink::create(['tenant_id' => $this->tenant('d')->id, 'sociamart_seller_id' => 'seller-d', 'sync_enabled' => true]);
        SociamartLink::whereKey($link->id)->update(['sync_enabled_backup' => false]); // it was off before the migration switched it on

        $this->migration(self::SYNC_MIGRATION)->down();

        $this->assertFalse($link->fresh()->sync_enabled);
    }

    public function test_a_store_that_is_off_stays_off_when_five_migrations_are_rolled_back_and_run_again(): void
    {
        $off = SociamartLink::create(['tenant_id' => $this->tenant('e')->id, 'sociamart_seller_id' => 'seller-e', 'sync_enabled' => true]);
        $on = SociamartLink::create(['tenant_id' => $this->tenant('f')->id, 'sociamart_seller_id' => 'seller-f', 'sync_enabled' => true]);
        app(LinkSociaMartStore::class)->handle(Tenant::find('e'), null, false); // the owner switches it off

        // Back past the Dec 21 migration (it, the Dec 22 one, the two Dec 23 ones and the flag migration), then forward again.
        $this->artisan('migrate:rollback', ['--step' => 5])->assertSuccessful();
        $this->assertFalse(Schema::hasColumn('sociamart_links', 'sync_explicitly_set'));
        $this->assertFalse(SociamartLink::find($off->id)->sync_enabled);

        $this->artisan('migrate')->assertSuccessful();

        $this->assertFalse(SociamartLink::find($off->id)->sync_enabled);
        $this->assertTrue(SociamartLink::find($on->id)->sync_enabled);
        $this->assertTrue(Schema::hasColumn('sociamart_links', 'sync_explicitly_set'));
    }

    public function test_a_production_style_off_store_with_only_a_backup_value_stays_off_after_the_same_rollback(): void
    {
        // Production: the flag migration snapshotted sync_enabled into the backup and marked the off store explicit.
        $off = SociamartLink::create(['tenant_id' => $this->tenant('g')->id, 'sociamart_seller_id' => 'seller-g', 'sync_enabled' => false]);
        SociamartLink::whereKey($off->id)->update(['sync_enabled_backup' => false, 'sync_explicitly_set' => true]);

        $this->artisan('migrate:rollback', ['--step' => 5])->assertSuccessful();
        $this->artisan('migrate')->assertSuccessful();

        $this->assertFalse(SociamartLink::find($off->id)->sync_enabled);
    }
}
