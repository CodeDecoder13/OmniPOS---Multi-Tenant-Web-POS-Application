<?php

namespace App\Services\Tenant;

use App\Support\BusinessTime;
use App\Support\Like;
use App\Enums\OrderStatus;
use App\Enums\TableStatus;
use App\Events\OrderVoided;
use App\Models\Tenant;
use App\Models\Tenant\Order;
use App\Models\Tenant\Table;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderService
{
    public function __construct(
        private InventoryService $inventoryService,
    ) {}
    public function list(Tenant $tenant, Request $request, ?int $branchId = null, int $perPage = 15): LengthAwarePaginator
    {
        $query = Order::forTenant($tenant)
            ->with(['customer:id,name,email,phone', 'creator:id,name', 'payments:id,order_id,refund_id,method,status,amount', 'items:id,order_id,product_id,product_name,quantity', 'items.product:id,tenant_id,name,image_path'])
            ->withCount('items');

        if ($branchId) {
            $query->where('branch_id', $branchId);
        }

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('order_number', Like::op(), Like::contains($search))
                  ->orWhereHas('customer', function ($q) use ($search) {
                      $q->where('name', Like::op(), Like::contains($search));
                  });
            });
        }

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        if ($dateFrom = $request->input('date_from')) {
            $query->where('created_at', '>=', BusinessTime::startOfDay($dateFrom));
        }

        if ($dateTo = $request->input('date_to')) {
            $query->where('created_at', '<=', BusinessTime::endOfDay($dateTo));
        }

        return $query->latest()->paginate($perPage)->withQueryString();
    }

    /**
     * Store-wide KPI figures for the Orders page. Honours the search and date
     * filters (and the cashier's branch) but not the status filter, so the
     * cards stay meaningful while the status tabs are used.
     *
     * @return array{total:int,pending:int,completed:int,voided:int,refunded:int,revenue:float,awaiting_count:int,awaiting_amount:float}
     */
    public function stats(Tenant $tenant, Request $request, ?int $branchId = null): array
    {
        $query = Order::forTenant($tenant);

        if ($branchId) {
            $query->where('branch_id', $branchId);
        }

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('order_number', Like::op(), Like::contains($search))
                  ->orWhereHas('customer', function ($q) use ($search) {
                      $q->where('name', Like::op(), Like::contains($search));
                  });
            });
        }

        if ($dateFrom = $request->input('date_from')) {
            $query->where('created_at', '>=', BusinessTime::startOfDay($dateFrom));
        }

        if ($dateTo = $request->input('date_to')) {
            $query->where('created_at', '<=', BusinessTime::endOfDay($dateTo));
        }

        $byStatus = (clone $query)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        $revenue = (float) (clone $query)->where('status', 'completed')
            ->selectRaw('coalesce(sum(total - coalesce(refunded_amount, 0)), 0) as revenue')
            ->value('revenue');

        // Pending orders with no money collected yet (e.g. cash on delivery).
        $awaiting = (clone $query)->where('status', 'pending')
            ->whereDoesntHave('payments', fn ($q) => $q->where('status', 'completed')->where('amount', '>', 0));

        return [
            'total' => (int) $byStatus->sum(),
            'pending' => (int) ($byStatus['pending'] ?? 0),
            'completed' => (int) ($byStatus['completed'] ?? 0),
            'voided' => (int) ($byStatus['voided'] ?? 0),
            'refunded' => (int) ($byStatus['refunded'] ?? 0),
            'revenue' => $revenue,
            'awaiting_count' => (clone $awaiting)->count(),
            'awaiting_amount' => (float) (clone $awaiting)->sum('total'),
        ];
    }

    public function findForTenant(Tenant $tenant, int $orderId, ?int $branchId = null): Order
    {
        $query = Order::forTenant($tenant)
            ->with(['items.product:id,tenant_id,name,image_path', 'items.staff:id,name', 'items.assistant:id,name', 'items.variations', 'items.itemAddons', 'payments', 'customer', 'creator:id,name', 'branch:id,name', 'voidedByUser:id,name', 'refunds.creator:id,name', 'refunds.items.orderItem']);

        if ($branchId) {
            $query->where('branch_id', $branchId);
        }

        return $query->findOrFail($orderId);
    }

    public function voidOrder(Order $order, ?int $userId = null, ?string $voidReason = null): Order
    {
        return DB::transaction(function () use ($order, $userId, $voidReason) {
            // Re-read under a lock so two simultaneous voids cannot both restock.
            $order = Order::where('id', $order->id)->lockForUpdate()->firstOrFail();

            if (! $order->canBeVoided()) {
                abort(422, 'This order cannot be voided.');
            }

            $order->update([
                'status' => OrderStatus::Voided,
                'voided_by' => $userId,
                'void_reason' => $voidReason,
                'voided_at' => now(),
            ]);

            $this->inventoryService->incrementForVoid($order, $userId ?? $order->created_by);

            // Reset table to Available if no other active orders use it
            if ($order->table_id) {
                $hasActiveOrders = Order::where('table_id', $order->table_id)
                    ->where('id', '!=', $order->id)
                    ->whereIn('status', [OrderStatus::Completed, OrderStatus::Pending])
                    ->exists();

                if (! $hasActiveOrders) {
                    Table::where('id', $order->table_id)->update(['status' => TableStatus::Available]);
                }
            }

            // Decrement promotion used_count if promotion was applied
            if ($order->promotion_id && $order->promotion) {
                $order->promotion->decrement('used_count');
            }

            $order = $order->fresh();

            $tenant = Tenant::find($order->tenant_id);
            OrderVoided::dispatch($order, $tenant, $voidReason);

            return $order;
        });
    }
}
