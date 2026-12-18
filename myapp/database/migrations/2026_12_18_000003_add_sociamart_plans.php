<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Additive: inserts the four SociaMart plans only when their slug is missing (production may never run seeders).
// Existing plans, including an existing "enterprise", are left exactly as they are. Keep in step with PlanSeeder.
return new class extends Migration
{
    public function up(): void
    {
        $plans = [
            ['Micro', 'micro', 1, 2, 100, ['1 branch', 'Up to 2 users', 'Up to 100 products', 'Basic POS and reports']],
            ['Small', 'small', 2, 4, 500, ['Up to 2 branches', 'Up to 4 users', 'Up to 500 products', 'Basic POS and reports']],
            ['Medium', 'medium', 5, 11, 5000, ['Up to 5 branches', 'Up to 11 users', 'Up to 5,000 products', 'AI Insights']],
            ['Enterprise', 'enterprise', null, null, null, ['Unlimited branches, users and products', 'AI Insights', 'Receipt design']],
        ];

        foreach ($plans as [$name, $slug, $branches, $users, $products, $features]) {
            if (DB::table('plans')->where('slug', $slug)->exists()) {
                continue;
            }

            DB::table('plans')->insert([
                'name' => $name, 'slug' => $slug, 'price' => 0, 'features' => json_encode($features),
                'max_branches' => $branches, 'max_users' => $users, 'max_products' => $products,
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Plans may already have stores on them; never delete.
    }
};
