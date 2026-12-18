<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Tenant\SociaMartStockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SociaMartStockController extends Controller
{
    public function __construct(private SociaMartStockService $stock) {}

    /** GET ?variant_ids=a,b (or variant_ids[]=a). */
    public function index(Request $request, string $slug): JsonResponse
    {
        [$tenant, $branchId] = $this->stock->resolve($slug);

        $filter = $request->query('variant_ids');
        $filter = is_string($filter) ? explode(',', $filter) : $filter;
        $request->merge(['variant_ids' => $filter]);
        $request->validate(['variant_ids' => ['nullable', 'array', 'max:500'], 'variant_ids.*' => ['string', 'max:255']]);

        return response()->json(['items' => $this->stock->levels($tenant, $branchId, $filter ?: null)]);
    }

    public function deduct(Request $request, string $slug): JsonResponse
    {
        [$tenant, $branchId] = $this->stock->resolve($slug);
        $data = $request->validate([
            'order_number' => ['required', 'string', 'max:100'],
            ...$this->itemRules(true),
        ]);

        [$result, $replayed] = $this->stock->deduct($tenant, $branchId, $data['order_number'], $this->lines($data['items']));

        return response()->json($result + ['replayed' => $replayed], $replayed ? 200 : 201);
    }

    public function restock(Request $request, string $slug): JsonResponse
    {
        [$tenant] = $this->stock->resolve($slug);
        $data = $request->validate([
            'order_number' => ['required', 'string', 'max:100'],
            // "cancel" is the key of a plain full cancel; a partial return under it would block that cancel with 409.
            'restock_id' => ['nullable', 'required_with:items', 'string', 'max:100', 'not_in:cancel'],
            ...$this->itemRules(false),
        ]);

        [$result, $replayed] = $this->stock->restock($tenant, $data['order_number'], $data['restock_id'] ?? null,
            isset($data['items']) ? $this->lines($data['items']) : null);

        return response()->json($result + ['replayed' => $replayed], $replayed ? 200 : 201);
    }

    private function itemRules(bool $required): array
    {
        return [
            'items' => [$required ? 'required' : 'nullable', 'array', 'min:1', 'max:100'],
            'items.*.variant_id' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'integer:strict', 'min:1', 'max:100000'],
        ];
    }

    /** @return array<string,int> repeated variants are summed */
    private function lines(array $items): array
    {
        $lines = [];
        foreach ($items as $i) {
            $lines[$i['variant_id']] = ($lines[$i['variant_id']] ?? 0) + (int) $i['quantity']; // integer:strict lets 3.0 through
        }

        return $lines;
    }
}
