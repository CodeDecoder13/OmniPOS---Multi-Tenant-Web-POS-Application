<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\Central\SyncPlanFromSociaMart;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class SociaMartPlanSyncController extends Controller
{
    /** Body: { seller_id, plan, plan_status? }. Only the store linked to seller_id can change. */
    public function __invoke(Request $request, SyncPlanFromSociaMart $sync): JsonResponse
    {
        $data = $request->validate([
            'seller_id' => ['required', 'string', 'max:255'],
            'plan' => ['required', 'string', 'max:50'],
            'plan_status' => ['nullable', 'string', 'max:50'],
        ]);

        $tenant = Tenant::where('sociamart_seller_id', $data['seller_id'])->first();
        if (! $tenant) {
            return response()->json(['message' => 'Unknown seller.'], 404);
        }

        try {
            $sync->handle($tenant, $data['plan'], $data['plan_status'] ?? null);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true]);
    }
}
