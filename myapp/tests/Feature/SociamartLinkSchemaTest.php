<?php

namespace Tests\Feature;

use App\Models\SociamartLink;
use App\Models\Tenant;
use App\Models\Tenant\SociamartItemLink;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SociamartLinkSchemaTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATIONS = [
        'database/migrations/2026_12_18_000001_add_sociamart_ids_to_users_and_tenants.php',
        'database/migrations/2026_12_18_000002_create_sociamart_link_tables.php',
    ];

    private function tenant(array $extra = []): Tenant
    {
        $id = fake()->uuid();

        return Tenant::create(array_merge([
            'id' => $id, 'name' => 'Shop '.$id, 'slug' => 'shop-'.$id, 'business_type' => 'retail', 'owner_id' => User::factory()->create()->id,
        ], $extra));
    }

    public function test_link_is_off_by_default_and_config_has_no_secrets(): void
    {
        $this->assertFalse(config('sociamart.enabled'));
        $this->assertNull(config('sociamart.client_id'));
        $this->assertNull(config('sociamart.client_secret'));
        $this->assertSame('micro', config('sociamart.plan_map.micro'));
        $this->assertContains('email', config('sociamart.scopes'));
    }

    public function test_new_columns_and_tables_exist(): void
    {
        $this->assertTrue(Schema::hasColumn('users', 'sociamart_user_id'));
        $this->assertTrue(Schema::hasColumn('tenants', 'sociamart_seller_id'));
        $this->assertTrue(Schema::hasTable('sociamart_links'));
        $this->assertTrue(Schema::hasTable('sociamart_item_links'));
    }

    public function test_sociamart_ids_are_unique_but_nullable(): void
    {
        User::factory()->count(2)->create(); // two nulls are fine
        User::factory()->create(['sociamart_user_id' => 'u1']);
        $this->expectException(QueryException::class);
        User::factory()->create(['sociamart_user_id' => 'u1']);
    }

    public function test_seller_id_is_unique_on_tenants(): void
    {
        $this->tenant(['sociamart_seller_id' => 's1']);
        $this->expectException(QueryException::class);
        $this->tenant(['sociamart_seller_id' => 's1']);
    }

    public function test_one_link_per_seller_and_per_tenant(): void
    {
        $tenant = $this->tenant();
        $link = SociamartLink::create(['tenant_id' => $tenant->id, 'sociamart_seller_id' => 's1']);

        $this->assertFalse($link->fresh()->sync_enabled);
        $this->assertTrue($tenant->sociamartLink->is($link));

        $this->expectException(QueryException::class);
        SociamartLink::create(['tenant_id' => $this->tenant()->id, 'sociamart_seller_id' => 's1']);
    }

    public function test_one_item_link_per_variant(): void
    {
        $tenant = $this->tenant();
        $productId = DB::table('products')->insertGetId([
            'tenant_id' => $tenant->id, 'name' => 'P', 'slug' => 'p', 'price' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $item = SociamartItemLink::create(['tenant_id' => $tenant->id, 'sociamart_variant_id' => 'v1', 'product_id' => $productId]);
        $this->assertSame($productId, $item->product->id);

        $this->expectException(QueryException::class);
        SociamartItemLink::create(['tenant_id' => $tenant->id, 'sociamart_variant_id' => 'v1', 'product_id' => $productId]);
    }

    public function test_migrations_apply_over_existing_rows_and_roll_back(): void
    {
        $migrations = array_map(fn ($p) => require base_path($p), self::MIGRATIONS);

        foreach (array_reverse($migrations) as $m) {
            $m->down();
        }
        $this->assertFalse(Schema::hasTable('sociamart_links'));
        $this->assertFalse(Schema::hasColumn('users', 'sociamart_user_id'));

        // Rows that predate the migration.
        $user = User::factory()->create();
        $tenant = $this->tenant();

        foreach ($migrations as $m) {
            $m->up();
        }
        $m->up(); // idempotent re-run

        $this->assertNull(DB::table('users')->where('id', $user->id)->value('sociamart_user_id'));
        $this->assertNull(DB::table('tenants')->where('id', $tenant->id)->value('sociamart_seller_id'));
        $this->assertTrue(Schema::hasTable('sociamart_item_links'));
    }
}
