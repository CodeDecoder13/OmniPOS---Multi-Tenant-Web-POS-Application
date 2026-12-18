<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Services\Tenant\PromotionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PresetDiscountTest extends TestCase
{
    use RefreshDatabase;

    public function test_senior_pwd_and_student_presets_take_20_percent_not_20_pesos(): void
    {
        $tenant = Tenant::create([
            'id' => 'test-store',
            'name' => 'Test Store',
            'slug' => 'test-store',
            'owner_id' => User::factory()->create()->id,
        ]);

        $service = new PromotionService;
        $service->seedPresetDiscounts($tenant);

        foreach (['SENIOR20', 'PWD20', 'STUDENT20'] as $code) {
            $result = $service->applyPromoCode($tenant, $code, 1000.00);

            $this->assertTrue($result['success'], $code);
            $this->assertEquals(200.00, $result['discount'], $code);
        }
    }
}
