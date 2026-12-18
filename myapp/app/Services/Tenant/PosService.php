<?php

namespace App\Services\Tenant;

use App\Support\Like;
use App\Support\TenantLock;
use App\Enums\KitchenStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\TableStatus;
use App\Events\OrderCompleted;
use App\Models\Tenant;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Order;
use App\Models\Tenant\Product;
use App\Enums\PromotionType;
use App\Models\Tenant\Promotion;
use App\Models\Tenant\SociamartCouponRedemption;
use App\Models\Tenant\Table;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PosService
{
    public function __construct(
        private InventoryService $inventoryService,
    ) {}
    public function getProducts(Tenant $tenant, Request $request, ?int $branchId = null, int $perPage = 20): LengthAwarePaginator
    {
        $query = Product::forTenant($tenant)
            ->where('products.is_active', true)
            ->with('category:id,name');

        $query->with(['variationGroups.options' => function ($q) {
            $q->where('is_active', true);
        }, 'addons' => function ($q) {
            $q->where('is_active', true);
        }]);

        if ($branchId) {
            $query->leftJoin('branch_product', function ($join) use ($branchId) {
                $join->on('products.id', '=', 'branch_product.product_id')
                    ->where('branch_product.branch_id', '=', $branchId);
            })
            ->where(function ($q) {
                $q->whereNull('branch_product.id')
                  ->orWhere('branch_product.is_available', true);
            })
            ->select([
                'products.id',
                'products.name',
                'products.image_path',
                'products.category_id',
                'products.sku',
                DB::raw('COALESCE(branch_product.custom_price, products.price) as price'),
            ]);
        } else {
            $query->select(['products.id', 'products.name', 'products.price', 'products.image_path', 'products.category_id', 'products.sku']);
        }

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('products.name', Like::op(), Like::contains($search))
                  ->orWhere('products.sku', Like::op(), Like::contains($search));
            });
        }

        if ($categoryId = $request->input('category_id')) {
            $query->where('products.category_id', $categoryId);
        }

        return $query->orderBy('products.name')->paginate($perPage)->withQueryString();
    }

    /** The one inactive promotion row every shared-coupon sale points at, so existing reports and receipts need no change. */
    private function couponPromotion(Tenant $tenant): Promotion
    {
        return Promotion::firstOrCreate(
            ['tenant_id' => $tenant->id, 'code' => 'SOCIAMART'],
            ['name' => 'SociaMart shared coupon', 'type' => PromotionType::Fixed, 'value' => 0, 'is_active' => false, 'description' => 'Shared coupons redeemed through SociaMart. Created automatically.'],
        );
    }

    public function checkout(Tenant $tenant, array $data, int $userId, ?int $branchId = null): Order
    {
        if ($branchId) {
            $branch = Branch::forTenant($tenant)->find($branchId);
            if ($branch) {
                if (! $branch->getSetting('pos_enabled')) {
                    throw new \Illuminate\Validation\ValidationException(
                        validator: \Illuminate\Support\Facades\Validator::make([], []),
                        response: response()->json(['message' => 'POS is not enabled for this branch.'], 422)
                    );
                }
                if ((! empty($data['discount_amount']) || ! empty($data['coupon_redemption_id'])) && ! $branch->getSetting('discounts_enabled')) {
                    throw new \Illuminate\Validation\ValidationException(
                        validator: \Illuminate\Support\Facades\Validator::make([], []),
                        response: response()->json(['message' => 'Discounts are not enabled for this branch.'], 422)
                    );
                }
            }
        }

        return DB::transaction(function () use ($tenant, $data, $userId, $branchId) {
            // If recalling a held order, delete it first
            if (! empty($data['order_id'])) {
                $heldOrder = Order::forTenant($tenant)
                    ->where('id', $data['order_id'])
                    ->where('status', OrderStatus::Pending)
                    ->whereNotNull('held_at')
                    ->first();

                if ($heldOrder) {
                    $heldOrder->items()->delete();
                    $heldOrder->delete();
                }
            }

            // Calculate totals from items
            $items = $data['items'];
            $productIds = collect($items)->pluck('product_id')->toArray();
            $products = Product::forTenant($tenant)
                ->with(['variationGroups.options', 'addons'])
                ->whereIn('id', $productIds)
                ->get()
                ->keyBy('id');

            // Validate all products are active
            foreach ($products as $product) {
                if (! $product->is_active) {
                    throw ValidationException::withMessages([
                        'items' => "Product \"{$product->name}\" is no longer available.",
                    ]);
                }
            }

            // Load branch price overrides
            $branchPrices = [];
            if ($branchId) {
                $branchPrices = DB::table('branch_product')
                    ->where('branch_id', $branchId)
                    ->whereIn('product_id', $productIds)
                    ->whereNotNull('custom_price')
                    ->pluck('custom_price', 'product_id')
                    ->toArray();
            }

            $subtotal = 0;
            $orderItems = [];

            $itemVariations = [];
            $itemAddons = [];

            foreach ($items as $index => $item) {
                $product = $products[$item['product_id']];
                $effectivePrice = $branchPrices[$product->id] ?? $product->price;

                // Variation and add-on prices are looked up on the server. The browser only says
                // which option/add-on was picked; a price it sends is ignored.
                $variationTotal = 0;
                if (!empty($item['variations'])) {
                    $resolved = [];
                    foreach ($item['variations'] as $variation) {
                        $group = $product->variationGroups->firstWhere('name', $variation['variation_group_name']);
                        $option = $group?->options->firstWhere('name', $variation['option_name']);
                        if (! $option) {
                            throw ValidationException::withMessages([
                                'items' => "Option \"{$variation['option_name']}\" is no longer available for \"{$product->name}\".",
                            ]);
                        }
                        $variationTotal += (float) $option->price_modifier;
                        $resolved[] = [
                            'variation_group_name' => $group->name,
                            'option_name' => $option->name,
                            'price_modifier' => (float) $option->price_modifier,
                        ];
                    }
                    $itemVariations[$index] = $resolved;
                }

                $addonTotal = 0;
                if (!empty($item['addons'])) {
                    $resolved = [];
                    foreach ($item['addons'] as $addon) {
                        $found = $product->addons->firstWhere('name', $addon['addon_name']);
                        if (! $found) {
                            throw ValidationException::withMessages([
                                'items' => "Add-on \"{$addon['addon_name']}\" is no longer available for \"{$product->name}\".",
                            ]);
                        }
                        $addonTotal += (float) $found->price;
                        $resolved[] = ['addon_name' => $found->name, 'addon_price' => (float) $found->price];
                    }
                    $itemAddons[$index] = $resolved;
                }

                $unitPrice = $effectivePrice + $variationTotal + $addonTotal;
                $itemSubtotal = $unitPrice * $item['quantity'];
                $subtotal += $itemSubtotal;

                $orderItems[] = [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'product_price' => $unitPrice,
                    'quantity' => $item['quantity'],
                    'subtotal' => $itemSubtotal,
                    'notes' => $item['notes'] ?? null,
                    'staff_member_id' => $item['staff_member_id'] ?? null,
                    // A second person on the line, only if they actually get a share of it.
                    'assistant_staff_member_id' => ! empty($item['assistant_share']) ? ($item['assistant_staff_member_id'] ?? null) : null,
                    'assistant_share' => ! empty($item['assistant_staff_member_id']) ? (float) ($item['assistant_share'] ?? 0) : 0,
                ];
            }

            // Calculate discount
            $discountAmount = 0;
            $discountType = $data['discount_type'] ?? null;

            if (! empty($data['discount_amount']) && $discountType) {
                if ($discountType === 'percentage') {
                    $discountAmount = round($subtotal * ($data['discount_amount'] / 100), 2);
                } else {
                    $discountAmount = $data['discount_amount'];
                }

                // A discount can never take more than the order is worth (no negative totals).
                $discountAmount = min((float) $discountAmount, (float) $subtotal);
            }

            $afterDiscount = max(0, $subtotal - $discountAmount);

            // Apply promotion discount
            $promotionId = $data['promotion_id'] ?? null;
            $promotionDiscount = 0;

            if ($promotionId) {
                $promotion = Promotion::forTenant($tenant)->where('id', $promotionId)->lockForUpdate()->first();
                if ($promotion && $promotion->isValid($afterDiscount)) {
                    if ($promotion->type->isPercentage()) {
                        $promotionDiscount = round($afterDiscount * (floatval($promotion->value) / 100), 2);
                    } else {
                        $promotionDiscount = floatval($promotion->value);
                    }

                    if ($promotion->max_discount && $promotionDiscount > floatval($promotion->max_discount)) {
                        $promotionDiscount = floatval($promotion->max_discount);
                    }

                    $afterDiscount = max(0, $afterDiscount - $promotionDiscount);
                    $promotion->increment('used_count');
                } else {
                    $promotionId = null;
                }
            }

            // A shared SociaMart coupon, redeemed earlier through RedeemSociaMartCoupon. Only the stored answer from SociaMart is used
            // (never an amount from the browser); it is stored like a promotion so reports, receipts and refunds treat it the same way.
            $coupon = null;
            if (! empty($data['coupon_redemption_id'])) {
                if ($promotionId) {
                    throw ValidationException::withMessages(['coupon_redemption_id' => 'Use either a promo or a shared coupon, not both.']);
                }
                $coupon = SociamartCouponRedemption::where('tenant_id', $tenant->id)->where('redemption_id', $data['coupon_redemption_id'])
                    ->whereNull('order_id')->lockForUpdate()->first(); // one sale only
                if (! $coupon) {
                    throw ValidationException::withMessages(['coupon_redemption_id' => 'That coupon is no longer available. Remove it and try again.']);
                }
                $promotionDiscount = $coupon->discountFor((float) $afterDiscount);
                $afterDiscount = max(0, $afterDiscount - $promotionDiscount);
                $promotionId = $this->couponPromotion($tenant)->id;
                Promotion::whereKey($promotionId)->increment('used_count');
            }

            // Calculate tax
            $taxRate = $tenant->data['tax_rate'] ?? 0;
            $taxInclusive = $tenant->data['tax_inclusive'] ?? false;
            $taxAmount = 0;

            if ($taxRate > 0) {
                if ($taxInclusive) {
                    $taxAmount = round($afterDiscount - ($afterDiscount / (1 + $taxRate / 100)), 2);
                    $total = $afterDiscount;
                } else {
                    $taxAmount = round($afterDiscount * ($taxRate / 100), 2);
                    $total = $afterDiscount + $taxAmount;
                }
            } else {
                $total = $afterDiscount;
            }

            // A tip is collected on top of the total. It is not revenue, so it is kept apart from `total`.
            $tipAmount = round(max(0, (float) ($data['tip_amount'] ?? 0)), 2);
            $tipStaffId = $tipAmount > 0 ? ($data['tip_staff_member_id'] ?? null) : null;
            $amountDue = round($total + $tipAmount, 2);

            // Validate payments total covers order total (plus tip)
            $payments = $data['payments'] ?? [];
            $paymentSum = collect($payments)->sum('amount');

            // For cash-only single payment, validate tendered >= total
            if (count($payments) === 1 && ($payments[0]['method'] ?? '') === 'cash') {
                if ($paymentSum < $amountDue) {
                    throw ValidationException::withMessages([
                        'payments' => "Amount tendered ({$paymentSum}) is less than the amount due ({$amountDue}).",
                    ]);
                }
            } elseif ($paymentSum < $amountDue) {
                throw ValidationException::withMessages([
                    'payments' => "Total payments ({$paymentSum}) must cover the amount due ({$amountDue}).",
                ]);
            }

            // Take the next number only now: the per-tenant lock lasts until commit, so asking for it
            // after all the pricing work keeps other checkouts waiting for as short a time as possible.
            $orderNumber = $this->generateOrderNumber($tenant);

            // Create order
            $tableId = $data['table_id'] ?? null;

            $order = Order::create([
                'tenant_id' => $tenant->id,
                'branch_id' => $branchId,
                'customer_id' => $data['customer_id'] ?? null,
                'order_number' => $orderNumber,
                'subtotal' => $subtotal,
                'discount_amount' => $discountAmount,
                'discount_type' => $discountType,
                'promotion_id' => $promotionId,
                'promotion_discount' => $promotionDiscount,
                'tax_amount' => $taxAmount,
                'total' => $total,
                'tip_amount' => $tipAmount,
                'tip_staff_member_id' => $tipStaffId,
                'notes' => $data['notes'] ?? null,
                'order_type' => $data['order_type'],
                'status' => OrderStatus::Completed,
                'created_by' => $userId,
                'shift_id' => $data['shift_id'] ?? null,
                'table_id' => $tableId,
                'receipt_token' => Str::random(64),
                'discount_customer_name' => $data['discount_customer_name'] ?? null,
                'discount_customer_id_number' => $data['discount_customer_id_number'] ?? null,
                'discount_customer_birthday' => $data['discount_customer_birthday'] ?? null,
            ]);

            $coupon?->update(['order_id' => $order->id]);

            // Mark table as occupied
            if ($tableId) {
                $table = Table::find($tableId);
                if ($table) {
                    $table->update(['status' => TableStatus::Occupied]);
                }
            }

            // Create order items
            $createdItems = [];
            foreach ($orderItems as $oi) {
                $createdItems[] = $order->items()->create($oi);
            }

            // Store variation/addon snapshots
            foreach ($createdItems as $index => $createdItem) {
                if (!empty($itemVariations[$index])) {
                    foreach ($itemVariations[$index] as $v) {
                        $createdItem->variations()->create([
                            'variation_group_name' => $v['variation_group_name'],
                            'option_name' => $v['option_name'],
                            'price_modifier' => $v['price_modifier'] ?? 0,
                        ]);
                    }
                }
                if (!empty($itemAddons[$index])) {
                    foreach ($itemAddons[$index] as $a) {
                        $createdItem->itemAddons()->create([
                            'addon_name' => $a['addon_name'],
                            'addon_price' => $a['addon_price'] ?? 0,
                        ]);
                    }
                }
            }

            // Send to kitchen if enabled
            if ($branchId) {
                $branch = Branch::forTenant($tenant)->find($branchId);
                if ($branch && $branch->getSetting('kitchen_display')) {
                    $order->update([
                        'kitchen_status' => KitchenStatus::New,
                        'kitchen_sent_at' => now(),
                    ]);
                }
            }

            // Decrement inventory
            $this->inventoryService->decrementForSale($tenant, $branchId, $items, $order->id, $userId);

            // Create payments (split payment support)
            foreach ($payments as $paymentData) {
                $method = $paymentData['method'];
                $amount = (float) $paymentData['amount'];
                $isCash = $method === 'cash';
                $changeAmount = 0;

                // For the last cash payment, calculate change
                if ($isCash && count($payments) === 1) {
                    $changeAmount = max(0, $amount - $amountDue);
                }

                $order->payments()->create([
                    'amount' => $isCash && count($payments) === 1 ? $amountDue : $amount,
                    'method' => $method,
                    'reference_number' => $paymentData['reference_number'] ?? null,
                    'status' => PaymentStatus::Completed,
                    'amount_tendered' => $isCash ? $amount : null,
                    'change_amount' => $changeAmount,
                ]);
            }

            if (! empty($data['appointment_id'])) {
                app(AppointmentService::class)->completeWithOrder($tenant, (int) $data['appointment_id'], $order);
            }

            $order = $order->load(['items.variations', 'items.itemAddons', 'items.staff:id,name', 'items.assistant:id,name', 'payments', 'customer:id,name', 'table:id,name', 'promotion:id,code,name']);

            OrderCompleted::dispatch($order, $tenant);

            return $order;
        });
    }

    private function generateOrderNumber(Tenant $tenant): string
    {
        TenantLock::acquire($tenant->id);
        $today = now('Asia/Manila')->format('Ymd');
        $prefix = "ORD-{$today}-";

        $lastOrder = Order::forTenant($tenant)
            ->where('order_number', 'like', "{$prefix}%")
            ->lockForUpdate()
            ->orderByDesc('order_number')
            ->first();

        if ($lastOrder) {
            $lastNumber = (int) str_replace($prefix, '', $lastOrder->order_number);
            $nextNumber = $lastNumber + 1;
        } else {
            $nextNumber = 1;
        }

        return $prefix . str_pad($nextNumber, 4, '0', STR_PAD_LEFT);
    }
}
