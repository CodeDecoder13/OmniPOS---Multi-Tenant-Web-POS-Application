<?php

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Seeder;

class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            [
                'name' => 'Free',
                'slug' => 'free',
                'price' => 0,
                'features' => [
                    'Single branch',
                    'Up to 3 users',
                    'Up to 100 products',
                    'Basic POS',
                    'Daily reports',
                    'Priority support',
                ],
                'max_branches' => 1,
                'max_users' => 3,
                'max_products' => 100,
            ],
            [
                'name' => 'Pro',
                'slug' => 'pro',
                'price' => 1499,
                'features' => [
                    'Up to 5 branches',
                    'Up to 25 users',
                    'Up to 5,000 products',
                    'Advanced POS with split payments',
                    'Hold & recall orders',
                    'Full & partial refunds',
                    'Advanced reports & analytics',
                    'End-of-day summary emails',
                    'Inventory management',
                    'Low stock notifications',
                    'Customer management & history',
                    'Digital receipts (email & link)',
                    'Priority support',
                ],
                'max_branches' => 5,
                'max_users' => 25,
                'max_products' => 5000,
            ],
            [
                'name' => 'Enterprise',
                'slug' => 'enterprise',
                'price' => 3999,
                'features' => [
                    'Unlimited branches',
                    'Unlimited users',
                    'Unlimited products',
                    'Full POS suite with all features',
                    'Real-time analytics & EOD reports',
                    'Advanced inventory & auto-reorder',
                    'Customer management & history',
                    'Digital receipts & custom branding',
                    'Low stock alerts (in-app & email)',
                    'Priority support',
                    'API access',
                ],
                'max_branches' => null,
                'max_users' => null,
                'max_products' => null,
            ],
        ];

        // SociaMart tiers, priced 0 (billing happens on SociaMart). Slugs match config('sociamart.plan_map').
        $sociamart = [
            ['name' => 'Micro', 'slug' => 'micro', 'features' => ['1 branch', 'Up to 2 users', 'Up to 100 products', 'Basic POS and reports'], 'max_branches' => 1, 'max_users' => 2, 'max_products' => 100],
            ['name' => 'Small', 'slug' => 'small', 'features' => ['Up to 2 branches', 'Up to 4 users', 'Up to 500 products', 'Basic POS and reports'], 'max_branches' => 2, 'max_users' => 4, 'max_products' => 500],
            ['name' => 'Medium', 'slug' => 'medium', 'features' => ['Up to 5 branches', 'Up to 11 users', 'Up to 5,000 products', 'AI Insights'], 'max_branches' => 5, 'max_users' => 11, 'max_products' => 5000],
        ];
        foreach ($sociamart as $plan) {
            Plan::updateOrCreate(['slug' => $plan['slug']], $plan + ['price' => 0]);
        }

        foreach ($plans as $plan) {
            // "enterprise" is also a SociaMart tier (already unlimited): never overwrite one that exists, e.g. the migration's price-0 row.
            $plan['slug'] === 'enterprise'
                ? Plan::firstOrCreate(['slug' => 'enterprise'], $plan)
                : Plan::updateOrCreate(['slug' => $plan['slug']], $plan);
        }
    }
}
