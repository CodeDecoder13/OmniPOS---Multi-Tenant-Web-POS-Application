<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Models\ReleaseNote;
use App\Models\Role;
use App\Models\Tenant\Order;
use App\Models\Tenant\OrderItem;
use App\Models\Tenant\Payment;
use App\Models\TenantUser;
use App\Services\SociaMart\MirrorSociaMartOrder;
use App\Services\Tenant\AIInsightsService;
use App\Support\BusinessTime;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    private const RANGES = [7, 30, 90, 180, 365];

    public function __construct(private readonly AIInsightsService $aiInsightsService) {}

    public function markReleaseNotesSeen(Request $request): RedirectResponse
    {
        $latestId = ReleaseNote::published()->max('id');

        if ($latestId) {
            $request->user()->update(['last_seen_release_note_id' => $latestId]);
        }

        return back();
    }

    public function index(Request $request, string $tenantSlug): Response|RedirectResponse
    {
        $tenant = $request->attributes->get('current_tenant');

        if ($tenant->branches()->count() === 0) {
            return redirect()->route('tenant.setup', ['tenant' => $tenant->slug]);
        }

        $branchesCount = $tenant->branches()->count();
        $activeBranchesCount = $tenant->branches()->where('is_active', true)->count();
        $usersCount = $tenant->users()->count();
        $rolesCount = Role::forTenant($tenant->id)->count();
        $categoriesCount = $tenant->categories()->count();
        $productsCount = $tenant->products()->count();

        $plan = $tenant->subscription?->plan;

        // Range picker for the charts: absent keeps the old windows (trend 7 days, the rest 30), so old orders
        // such as imported SociaMart history can be shown by picking a longer one.
        $range = in_array((int) $request->query('range'), self::RANGES, true) ? (int) $request->query('range') : null;
        $trendDays = $range ?? 7;
        $windowDays = $range ?? 30;

        // Today's metrics
        // "Today" is the shop's local day; stored times are UTC, so use the local day's UTC edges.
        $today = BusinessTime::today();
        $todayOrders = Order::forTenant($tenant)
            ->where('status', OrderStatus::Completed)
            ->whereBetween('created_at', [BusinessTime::startOfDay($today), BusinessTime::endOfDay($today)]);

        $todayRevenue = (clone $todayOrders)->sum(DB::raw('total - refunded_amount'));
        $todayOrderCount = (clone $todayOrders)->count();

        // Yesterday for comparison
        $yesterday = $today->copy()->subDay();
        $yesterdayRevenue = Order::forTenant($tenant)
            ->where('status', OrderStatus::Completed)
            ->whereBetween('created_at', [BusinessTime::startOfDay($yesterday), BusinessTime::endOfDay($yesterday)])
            ->sum(DB::raw('total - refunded_amount'));

        // Sales trend (single query): daily up to 31 days, monthly beyond that. Dated by the order's own date.
        $sevenDaysAgo = $today->copy()->subDays($trendDays - 1);
        if ($trendDays > 31) {
            $sevenDaysAgo->startOfMonth();
        }
        $localDay = BusinessTime::localSql('created_at');
        $trendData = Order::forTenant($tenant)
            ->where('status', OrderStatus::Completed)
            ->where('created_at', '>=', BusinessTime::startOfDay($sevenDaysAgo))
            ->select(
                DB::raw("DATE({$localDay}) as date"),
                DB::raw('SUM(total - refunded_amount) as revenue'),
                DB::raw('COUNT(*) as orders')
            )
            ->groupBy(DB::raw("DATE({$localDay})"))
            ->get()
            ->keyBy('date');

        $salesTrend = $this->trendPoints($today, $trendDays, $trendData);
        // Order status breakdown (default last 30 days)
        $ordersByStatus = Order::forTenant($tenant)
            ->where('created_at', '>=', Carbon::now()->subDays($windowDays))
            ->select('status', DB::raw('count(*) as count'))
            ->groupBy('status')
            ->pluck('count', 'status')
            ->toArray();

        // Payment method breakdown
        $paymentsByMethod = Payment::whereHas('order', function ($q) use ($tenant) {
            $q->where('tenant_id', $tenant->id)
                ->where('status', OrderStatus::Completed);
        })
            ->where('created_at', '>=', Carbon::now()->subDays($windowDays))
            ->select('method', DB::raw('sum(amount) as total'))
            ->groupBy('method')
            ->pluck('total', 'method')
            ->map(fn ($v) => round((float) $v, 2))
            ->toArray();

        // Top 5 products
        $topProducts = OrderItem::whereHas('order', function ($q) use ($tenant, $windowDays) {
            $q->where('tenant_id', $tenant->id)
                ->where('status', OrderStatus::Completed)
                ->where('created_at', '>=', Carbon::now()->subDays($windowDays));
        })
            // Net of refunded items, like the revenue figures.
            ->select(
                'product_name',
                DB::raw('sum(quantity - coalesce((select sum(ri.quantity) from refund_items ri where ri.order_item_id = order_items.id), 0)) as qty'),
                DB::raw('sum(subtotal - coalesce((select sum(ri.amount) from refund_items ri where ri.order_item_id = order_items.id), 0)) as revenue'),
            )
            ->groupBy('product_name')
            ->orderByDesc('revenue')
            ->limit(5)
            ->get()
            ->map(fn ($item) => [
                'name' => $item->product_name,
                'qty' => (int) $item->qty,
                'revenue' => round((float) $item->revenue, 2),
            ])
            ->toArray();

        // Recent orders (last 10)
        $recentOrders = Order::forTenant($tenant)
            ->with('branch:id,name')
            ->latest()
            ->limit(10)
            ->get()
            ->map(fn ($order) => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'total' => round((float) $order->total, 2),
                'status' => $order->status,
                'branch' => $order->branch?->name ?? '-',
                'sociamart' => str_starts_with((string) $order->notes, MirrorSociaMartOrder::NOTE),
                'created_at' => $order->created_at->diffForHumans(),
            ])
            ->toArray();

        // Check if current user needs PIN setup
        $currentTenantUser = TenantUser::where('tenant_id', $tenant->id)
            ->where('user_id', $request->user()->id)
            ->first();
        $needsPinSetup = $currentTenantUser && ! $currentTenantUser->pos_pin;

        $unreadReleaseNotes = [];
        if ($request->session()->get('showWelcome', false)) {
            $unreadReleaseNotes = ReleaseNote::published()
                ->newerThan($request->user()->last_seen_release_note_id)
                ->latest('published_at')
                ->limit(3)
                ->get()
                ->toArray();
        }

        return Inertia::render('tenant/Dashboard', [
            'releaseNotes' => $unreadReleaseNotes,
            'stats' => [
                'branches_count' => $branchesCount,
                'active_branches_count' => $activeBranchesCount,
                'users_count' => $usersCount,
                'roles_count' => $rolesCount,
                'categories_count' => $categoriesCount,
                'products_count' => $productsCount,
                'plan_name' => $plan?->name ?? 'No Plan',
                'subscription_status' => $tenant->subscription?->status ?? 'none',
                'max_branches' => $plan?->max_branches,
                'max_users' => $plan?->max_users,
                'max_products' => $plan?->max_products,
            ],
            'todayRevenue' => round((float) $todayRevenue, 2),
            'todayOrderCount' => $todayOrderCount,
            'yesterdayRevenue' => round((float) $yesterdayRevenue, 2),
            'range' => $range ?? 0,
            'salesTrend' => $salesTrend,
            'ordersByStatus' => $ordersByStatus,
            'paymentsByMethod' => $paymentsByMethod,
            'topProducts' => $topProducts,
            'recentOrders' => $recentOrders,
            'needsPinSetup' => $needsPinSetup,
            'aiInsights' => in_array($plan?->slug, ['pro', 'medium', 'enterprise'])
                ? $this->aiInsightsService->getSummary($tenant)
                : null,
        ]);
    }

    /**
     * One point per day (31 days or fewer) or per calendar month, oldest first, zero-filled.
     *
     * @param  Collection<string,object>  $byDay
     * @return list<array{date:string,day:string,revenue:float,orders:int}>
     */
    private function trendPoints(Carbon $today, int $days, Collection $byDay): array
    {
        $points = [];
        if ($days <= 31) {
            for ($i = $days - 1; $i >= 0; $i--) {
                $date = $today->copy()->subDays($i);
                $row = $byDay->get($date->format('Y-m-d'));
                $points[] = [
                    'date' => $date->format('M d'), 'day' => $date->format('D'),
                    'revenue' => round((float) ($row->revenue ?? 0), 2), 'orders' => (int) ($row->orders ?? 0),
                ];
            }

            return $points;
        }

        $first = $today->copy()->subDays($days - 1)->startOfMonth();
        for ($month = $first->copy(); $month->lte($today); $month->addMonth()) {
            $key = $month->format('Y-m');
            $rows = $byDay->filter(fn ($row, $date) => str_starts_with((string) $date, $key));
            $points[] = [
                'date' => $month->format('M Y'), 'day' => $month->format('M'),
                'revenue' => round((float) $rows->sum('revenue'), 2), 'orders' => (int) $rows->sum('orders'),
            ];
        }

        return $points;
    }
}
