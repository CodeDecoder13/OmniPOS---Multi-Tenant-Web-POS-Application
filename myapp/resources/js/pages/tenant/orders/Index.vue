<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { ChevronRight, Clock, CheckCircle2, Globe2, ImageOff, Package, Search, ShoppingBag, Store, Wallet, X } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import OrderStatusPill from '@/components/OrderStatusPill.vue';
import Pagination from '@/components/Pagination.vue';
import PaymentChip from '@/components/PaymentChip.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useCurrency } from '@/composables/useCurrency';
import { useTenant } from '@/composables/useTenant';
import TenantLayout from '@/layouts/TenantLayout.vue';
import { initials, isOnlineOrder, paymentSummary } from '@/lib/orderPresentation';
import type { Order, PaginatedData } from '@/types';

const props = defineProps<{
    orders: PaginatedData<Order>;
    filters: { search?: string; status?: string; date_from?: string; date_to?: string };
}>();

const { tenantUrl } = useTenant();
const { formatCurrency } = useCurrency();

const search = ref(props.filters.search ?? '');
const statusFilter = ref(props.filters.status ?? 'all');
const dateFrom = ref(props.filters.date_from ?? '');
const dateTo = ref(props.filters.date_to ?? '');

const tabs = [
    { value: 'all', label: 'All' },
    { value: 'pending', label: 'Pending' },
    { value: 'completed', label: 'Completed' },
    { value: 'voided', label: 'Voided' },
    { value: 'refunded', label: 'Refunded' },
];

// Cards describe the orders in view (filters and page); the total follows the filters.
const stats = computed(() => {
    const data = props.orders.data;
    const completed = data.filter((o) => o.status === 'completed');
    const pending = data.filter((o) => o.status === 'pending');
    const awaiting = pending.filter((o) => paymentSummary(o).tone === 'unpaid');

    return {
        total: props.orders.total,
        shown: data.length,
        completed: completed.length,
        pending: pending.length,
        revenue: completed.reduce((sum, o) => sum + Number(o.total), 0),
        awaitingAmount: awaiting.reduce((sum, o) => sum + Number(o.total), 0),
        awaitingCount: awaiting.length,
    };
});

const hasFilters = computed(() => !!(search.value || dateFrom.value || dateTo.value || statusFilter.value !== 'all'));

function applyFilters() {
    router.get(
        tenantUrl('orders'),
        {
            search: search.value || undefined,
            status: statusFilter.value !== 'all' ? statusFilter.value : undefined,
            date_from: dateFrom.value || undefined,
            date_to: dateTo.value || undefined,
        },
        { preserveState: true, replace: true },
    );
}

function clearFilters() {
    search.value = '';
    dateFrom.value = '';
    dateTo.value = '';
    statusFilter.value = 'all';
}

let debounceTimer: ReturnType<typeof setTimeout>;
watch(search, () => {
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(applyFilters, 300);
});
watch([statusFilter, dateFrom, dateTo], applyFilters);

function formatDate(date: string) {
    return new Date(date).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
}

function thumbs(order: Order) {
    return (order.items ?? []).slice(0, 3);
}

function firstName(order: Order) {
    return order.items?.[0]?.product_name ?? 'Order items';
}

function moreCount(order: Order) {
    return Math.max(0, (order.items_count ?? order.items?.length ?? 0) - 1);
}

function open(order: Order, e: MouseEvent) {
    if ((e.target as HTMLElement).closest('a,button')) {
return;
}

    router.visit(tenantUrl(`orders/${order.id}`));
}

const breadcrumbs = [{ title: 'Orders', href: tenantUrl('orders') }];
</script>

<template>
    <TenantLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-5 p-4 sm:gap-6 sm:p-6">
            <!-- Header -->
            <div class="relative overflow-hidden rounded-2xl border bg-gradient-to-br from-brand-600 via-brand-600 to-brand-700 p-5 text-white shadow-sm sm:p-6">
                <div class="pointer-events-none absolute -right-10 -top-12 h-44 w-44 rounded-full bg-white/10 blur-2xl" aria-hidden="true" />
                <div class="relative flex flex-col gap-1">
                    <div class="flex items-center gap-3">
                        <div class="flex h-11 w-11 items-center justify-center rounded-xl bg-white/15 ring-1 ring-white/25">
                            <ShoppingBag class="h-5 w-5" />
                        </div>
                        <div>
                            <h1 class="text-2xl font-bold tracking-tight">{{ $t('orders.title') }}</h1>
                            <p class="text-sm text-white/80">Every in-store and SociaMart online order, with its payment, in one place.</p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- KPI cards -->
            <div class="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4">
                <div class="group rounded-2xl border bg-card p-4 shadow-sm transition-all hover:-translate-y-0.5 hover:shadow-md">
                    <div class="flex items-start justify-between">
                        <p class="text-xs font-medium text-muted-foreground">Total orders</p>
                        <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-indigo-100 text-indigo-600 dark:bg-indigo-900/30 dark:text-indigo-300"><Package class="h-4 w-4" /></span>
                    </div>
                    <p class="mt-2 text-2xl font-bold tracking-tight tabular-nums">{{ stats.total }}</p>
                    <p class="mt-0.5 text-xs text-muted-foreground">{{ hasFilters ? 'matching your filters' : 'all time' }}</p>
                </div>
                <div class="group rounded-2xl border bg-card p-4 shadow-sm transition-all hover:-translate-y-0.5 hover:shadow-md">
                    <div class="flex items-start justify-between">
                        <p class="text-xs font-medium text-muted-foreground">Pending</p>
                        <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-amber-100 text-amber-600 dark:bg-amber-900/30 dark:text-amber-300"><Clock class="h-4 w-4" /></span>
                    </div>
                    <p class="mt-2 text-2xl font-bold tracking-tight tabular-nums">{{ stats.pending }}</p>
                    <p class="mt-0.5 text-xs text-muted-foreground">
                        <template v-if="stats.awaitingCount">{{ formatCurrency(stats.awaitingAmount) }} to collect</template>
                        <template v-else>nothing waiting</template>
                    </p>
                </div>
                <div class="group rounded-2xl border bg-card p-4 shadow-sm transition-all hover:-translate-y-0.5 hover:shadow-md">
                    <div class="flex items-start justify-between">
                        <p class="text-xs font-medium text-muted-foreground">Completed</p>
                        <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-emerald-100 text-emerald-600 dark:bg-emerald-900/30 dark:text-emerald-300"><CheckCircle2 class="h-4 w-4" /></span>
                    </div>
                    <p class="mt-2 text-2xl font-bold tracking-tight tabular-nums">{{ stats.completed }}</p>
                    <p class="mt-0.5 text-xs text-muted-foreground">of {{ stats.shown }} shown</p>
                </div>
                <div class="group rounded-2xl border bg-card p-4 shadow-sm transition-all hover:-translate-y-0.5 hover:shadow-md">
                    <div class="flex items-start justify-between">
                        <p class="text-xs font-medium text-muted-foreground">Revenue</p>
                        <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-purple-100 text-purple-600 dark:bg-purple-900/30 dark:text-purple-300"><Wallet class="h-4 w-4" /></span>
                    </div>
                    <p class="mt-2 text-2xl font-bold tracking-tight tabular-nums">{{ formatCurrency(stats.revenue) }}</p>
                    <p class="mt-0.5 text-xs text-muted-foreground">from completed orders shown</p>
                </div>
            </div>

            <!-- Filters -->
            <div class="rounded-2xl border bg-card p-3 shadow-sm sm:p-4">
                <div class="flex flex-wrap gap-1.5" role="tablist" aria-label="Order status">
                    <button
                        v-for="tab in tabs"
                        :key="tab.value"
                        type="button"
                        role="tab"
                        :aria-selected="statusFilter === tab.value"
                        class="rounded-full px-3.5 py-1.5 text-sm font-medium transition-colors"
                        :class="statusFilter === tab.value ? 'bg-brand-600 text-white shadow-sm' : 'bg-muted text-muted-foreground hover:bg-muted/70 hover:text-foreground'"
                        @click="statusFilter = tab.value"
                    >
                        {{ tab.label }}
                    </button>
                </div>
                <div class="mt-3 flex flex-col gap-3 sm:flex-row sm:items-center">
                    <div class="relative flex-1">
                        <Search class="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                        <Input v-model="search" placeholder="Search order # or customer..." class="pl-9" />
                    </div>
                    <div class="flex flex-wrap items-center gap-3">
                        <Input v-model="dateFrom" type="date" class="w-full sm:w-[160px]" aria-label="From date" />
                        <Input v-model="dateTo" type="date" class="w-full sm:w-[160px]" aria-label="To date" />
                        <Button v-if="hasFilters" variant="ghost" size="sm" @click="clearFilters"><X class="mr-1 h-4 w-4" />Clear</Button>
                    </div>
                </div>
            </div>

            <!-- Table (md and up) -->
            <div class="hidden overflow-hidden rounded-2xl border bg-card shadow-sm md:block">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b bg-muted/40 text-xs uppercase tracking-wide text-muted-foreground">
                            <th class="px-4 py-3 text-left font-semibold">Order</th>
                            <th class="px-4 py-3 text-left font-semibold">Customer</th>
                            <th class="px-4 py-3 text-left font-semibold">Payment</th>
                            <th class="px-4 py-3 text-right font-semibold">Total</th>
                            <th class="px-4 py-3 text-left font-semibold">Status</th>
                            <th class="w-10 px-2 py-3" />
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="order in orders.data"
                            :key="order.id"
                            class="group cursor-pointer border-b transition-colors last:border-0 hover:bg-brand-50/40 dark:hover:bg-muted/30"
                            @click="open(order, $event)"
                        >
                            <td class="px-4 py-3.5">
                                <div class="flex items-center gap-3">
                                    <div class="flex -space-x-3">
                                        <div v-for="item in thumbs(order)" :key="item.id" class="h-11 w-11 overflow-hidden rounded-lg border-2 border-card bg-muted shadow-sm transition-transform group-hover:scale-105">
                                            <img v-if="item.product?.image_url" :src="item.product.image_url" :alt="item.product_name" class="h-full w-full object-cover" loading="lazy" />
                                            <div v-else class="flex h-full w-full items-center justify-center text-muted-foreground"><ImageOff class="h-4 w-4" /></div>
                                        </div>
                                    </div>
                                    <div class="min-w-0">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span class="font-mono text-xs font-semibold">{{ order.order_number }}</span>
                                            <span v-if="isOnlineOrder(order)" class="inline-flex items-center gap-1 rounded-full bg-violet-50 px-2 py-0.5 text-[10px] font-semibold text-violet-700 ring-1 ring-inset ring-violet-200 dark:bg-violet-900/30 dark:text-violet-300 dark:ring-violet-800"><Globe2 class="h-3 w-3" />SociaMart</span>
                                            <span v-else class="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-semibold text-slate-600 ring-1 ring-inset ring-slate-200 dark:bg-slate-800/60 dark:text-slate-300 dark:ring-slate-700"><Store class="h-3 w-3" />In-store</span>
                                        </div>
                                        <p class="mt-0.5 max-w-[240px] truncate text-sm text-foreground">{{ firstName(order) }}<span v-if="moreCount(order)" class="text-muted-foreground"> +{{ moreCount(order) }} more</span></p>
                                        <p class="text-xs text-muted-foreground">{{ formatDate(order.created_at) }}</p>
                                    </div>
                                </div>
                            </td>
                            <td class="px-4 py-3.5">
                                <div class="flex items-center gap-2.5">
                                    <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-brand-100 text-xs font-bold text-brand-700 dark:bg-brand-900/40 dark:text-brand-200">{{ initials(order.customer?.name) }}</span>
                                    <div class="min-w-0">
                                        <p class="truncate font-medium">{{ order.customer?.name ?? 'Walk-in' }}</p>
                                        <p v-if="order.customer?.email || order.customer?.phone" class="max-w-[200px] truncate text-xs text-muted-foreground">{{ order.customer?.email ?? order.customer?.phone }}</p>
                                    </div>
                                </div>
                            </td>
                            <td class="px-4 py-3.5"><PaymentChip :order="order" /></td>
                            <td class="px-4 py-3.5 text-right font-semibold tabular-nums">{{ formatCurrency(order.total) }}</td>
                            <td class="px-4 py-3.5"><OrderStatusPill :status="order.status" /></td>
                            <td class="px-2 py-3.5 text-muted-foreground">
                                <Link :href="tenantUrl(`orders/${order.id}`)" aria-label="View order" class="flex h-8 w-8 items-center justify-center rounded-full transition-all group-hover:translate-x-0.5 group-hover:bg-muted group-hover:text-foreground"><ChevronRight class="h-4 w-4" /></Link>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Cards (below md) -->
            <div class="flex flex-col gap-3 md:hidden">
                <Link v-for="order in orders.data" :key="order.id" :href="tenantUrl(`orders/${order.id}`)" class="rounded-2xl border bg-card p-4 shadow-sm transition-shadow hover:shadow-md">
                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span class="font-mono text-xs font-semibold">{{ order.order_number }}</span>
                                <span v-if="isOnlineOrder(order)" class="inline-flex items-center gap-1 rounded-full bg-violet-50 px-2 py-0.5 text-[10px] font-semibold text-violet-700 ring-1 ring-inset ring-violet-200 dark:bg-violet-900/30 dark:text-violet-300 dark:ring-violet-800"><Globe2 class="h-3 w-3" />SociaMart</span>
                            </div>
                            <p class="text-xs text-muted-foreground">{{ formatDate(order.created_at) }}</p>
                        </div>
                        <OrderStatusPill :status="order.status" />
                    </div>
                    <div class="mt-3 flex items-center gap-3">
                        <div class="flex -space-x-3">
                            <div v-for="item in thumbs(order)" :key="item.id" class="h-11 w-11 overflow-hidden rounded-lg border-2 border-card bg-muted">
                                <img v-if="item.product?.image_url" :src="item.product.image_url" :alt="item.product_name" class="h-full w-full object-cover" loading="lazy" />
                                <div v-else class="flex h-full w-full items-center justify-center text-muted-foreground"><ImageOff class="h-4 w-4" /></div>
                            </div>
                        </div>
                        <p class="min-w-0 truncate text-sm">{{ firstName(order) }}<span v-if="moreCount(order)" class="text-muted-foreground"> +{{ moreCount(order) }} more</span></p>
                    </div>
                    <div class="mt-3 flex items-end justify-between border-t pt-3">
                        <div class="flex items-center gap-2">
                            <span class="flex h-7 w-7 items-center justify-center rounded-full bg-brand-100 text-[11px] font-bold text-brand-700 dark:bg-brand-900/40 dark:text-brand-200">{{ initials(order.customer?.name) }}</span>
                            <span class="text-sm">{{ order.customer?.name ?? 'Walk-in' }}</span>
                        </div>
                        <div class="flex flex-col items-end gap-1">
                            <span class="text-base font-bold tabular-nums">{{ formatCurrency(order.total) }}</span>
                            <PaymentChip :order="order" />
                        </div>
                    </div>
                </Link>
            </div>

            <!-- Empty state -->
            <div v-if="orders.data.length === 0" class="flex flex-col items-center gap-3 rounded-2xl border border-dashed bg-card px-4 py-16 text-center">
                <div class="flex h-14 w-14 items-center justify-center rounded-full bg-muted"><ShoppingBag class="h-7 w-7 text-muted-foreground" /></div>
                <div>
                    <p class="font-semibold">{{ hasFilters ? 'No orders match these filters' : 'No orders yet' }}</p>
                    <p class="mt-1 text-sm text-muted-foreground">{{ hasFilters ? 'Try a different status, date range or search.' : 'Sales from the till and from SociaMart will show up here.' }}</p>
                </div>
                <Button v-if="hasFilters" variant="outline" size="sm" @click="clearFilters">Clear filters</Button>
            </div>

            <Pagination :data="orders" />
        </div>
    </TenantLayout>
</template>
