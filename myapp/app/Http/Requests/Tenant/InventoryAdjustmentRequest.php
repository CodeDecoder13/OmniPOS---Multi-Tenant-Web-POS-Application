<?php

namespace App\Http\Requests\Tenant;

use App\Enums\AdjustmentType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InventoryAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => [
                'required_with:quantity_change',
                Rule::enum(AdjustmentType::class)->except([
                    AdjustmentType::Sale,
                    AdjustmentType::Return,
                    AdjustmentType::SociamartOrder,
                    AdjustmentType::SociamartCancel,
                ]),
            ],
            'quantity_change' => ['nullable', 'integer'],
            'reason' => ['nullable', 'string', 'max:500'],
            'low_stock_threshold' => ['nullable', 'integer', 'min:0'],
            'reorder_point' => ['nullable', 'integer', 'min:0'],
            'reorder_quantity' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
