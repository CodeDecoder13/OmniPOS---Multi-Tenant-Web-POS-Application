<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { BarChart3, Package, CreditCard, Users, GitBranch, Warehouse, Receipt, TrendingUp } from 'lucide-vue-next';
import { ref, watch } from 'vue';
import InfoTip from '@/components/InfoTip.vue';
import BranchComparisonChart from '@/components/reports/BranchComparisonChart.vue';
import ExportButton from '@/components/reports/ExportButton.vue';
import ForecastChart from '@/components/reports/ForecastChart.vue';
import InventoryReportChart from '@/components/reports/InventoryReportChart.vue';
import OperatorTable from '@/components/reports/OperatorTable.vue';
import PaymentBreakdownChart from '@/components/reports/PaymentBreakdownChart.vue';
import ReportFilterBar from '@/components/reports/ReportFilterBar.vue';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTenant } from '@/composables/useTenant';
import TenantLayout from '@/layouts/TenantLayout.vue';
import SummaryCards from '@/components/reports/SummaryCards.vue';
import SalesTrendChart from '@/components/reports/SalesTrendChart.vue';
import TopProductsChart from '@/components/reports/TopProductsChart.vue';
import TaxReportChart from '@/components/reports/TaxReportChart.vue';
import type {
    Branch,
    BranchComparisonItem,
    OperatorPerformanceItem,
    PaymentBreakdownItem,
    ReportFilters,
    ReportSummary,
    SalesTrend,
    TopProducts,
    InventoryReport,
    TaxReport,
    ForecastData,
} from '@/types';

const props = defineProps<{
    filters: ReportFilters;
    summary: ReportSummary;
    salesTrend: SalesTrend;
    topProducts: TopProducts;
    paymentBreakdown: PaymentBreakdownItem[];
    operatorPerformance: OperatorPerformanceItem[];
    branchComparison: BranchComparisonItem[];
    inventoryReport: InventoryReport;
    taxReport: TaxReport;
    forecast: ForecastData;
    branches: Pick<Branch, 'id' | 'name'>[];
}>();

const { tenantUrl } = useTenant();

// Keep the selected tab in the URL so a refresh or shared link lands on the same report.
const tabs = ['overview', 'products', 'payments', 'team', 'inventory', 'tax', 'forecast'];
const urlTab = new URLSearchParams(window.location.search).get('tab') ?? '';
const activeTab = ref(tabs.includes(urlTab) ? urlTab : 'overview');
watch(activeTab, (tab) => {
    const url = new URL(window.location.href);
    url.searchParams.set('tab', tab);
    window.history.replaceState(window.history.state, '', url);
});

const exportTypeMap: Record<string, string> = {
    overview: 'sales_summary',
    products: 'products',
    payments: 'payments',
    team: 'operators',
    branches: 'branches',
    inventory: 'inventory',
    tax: 'tax',
};

function applyFilters(filters: { date_from: string; date_to: string; period: string; branch_id: number | null }) {
    router.get(tenantUrl('reports'), {
        date_from: filters.date_from,
        date_to: filters.date_to,
        period: filters.period,
        branch_id: filters.branch_id ?? undefined,
    }, { preserveState: true, replace: true });
}

const breadcrumbs = [{ title: 'Reports', href: tenantUrl('reports') }];
</script>

<template>
    <TenantLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4 sm:gap-6 sm:p-6">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex items-center gap-3">
                    <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-gradient-to-br from-brand-500 to-emerald-600 text-white shadow-md">
                        <BarChart3 class="h-5 w-5" />
                    </div>
                    <div>
                        <h1 class="text-2xl font-bold tracking-tight">Reports</h1>
                        <p class="text-sm text-muted-foreground">Analytics and insights for your business</p>
                    </div>
                </div>
                <div class="flex items-center gap-2">
                    <ExportButton :type="exportTypeMap[activeTab] ?? 'sales_summary'" :filters="filters" class="w-full sm:w-auto" />
                    <InfoTip label="About export" text="Exports the current tab for the selected dates." />
                </div>
            </div>

            <ReportFilterBar :filters="filters" :branches="branches" @apply="applyFilters" />

            <SummaryCards :summary="summary" />

            <Tabs v-model="activeTab" default-value="overview">
                <div class="overflow-x-auto">
                <TabsList class="h-auto w-full flex-wrap gap-1 rounded-xl bg-muted/60 p-1 backdrop-blur">
                    <TabsTrigger value="overview" class="gap-2 rounded-lg px-4 py-2.5 text-sm data-[state=active]:bg-background data-[state=active]:shadow-sm">
                        <BarChart3 class="h-4 w-4" />
                        Overview
                    </TabsTrigger>
                    <TabsTrigger value="products" class="gap-2 rounded-lg px-4 py-2.5 text-sm data-[state=active]:bg-background data-[state=active]:shadow-sm">
                        <Package class="h-4 w-4" />
                        Products
                    </TabsTrigger>
                    <TabsTrigger value="payments" class="gap-2 rounded-lg px-4 py-2.5 text-sm data-[state=active]:bg-background data-[state=active]:shadow-sm">
                        <CreditCard class="h-4 w-4" />
                        Payments
                    </TabsTrigger>
                    <TabsTrigger value="team" class="gap-2 rounded-lg px-4 py-2.5 text-sm data-[state=active]:bg-background data-[state=active]:shadow-sm">
                        <Users class="h-4 w-4" />
                        Team
                    </TabsTrigger>
                    <TabsTrigger v-if="branches.length > 1" value="branches" class="gap-2 rounded-lg px-4 py-2.5 text-sm data-[state=active]:bg-background data-[state=active]:shadow-sm">
                        <GitBranch class="h-4 w-4" />
                        Branches
                    </TabsTrigger>
                    <TabsTrigger value="inventory" class="gap-2 rounded-lg px-4 py-2.5 text-sm data-[state=active]:bg-background data-[state=active]:shadow-sm">
                        <Warehouse class="h-4 w-4" />
                        Inventory
                    </TabsTrigger>
                    <TabsTrigger value="tax" class="gap-2 rounded-lg px-4 py-2.5 text-sm data-[state=active]:bg-background data-[state=active]:shadow-sm">
                        <Receipt class="h-4 w-4" />
                        Tax
                    </TabsTrigger>
                    <TabsTrigger value="forecast" class="gap-2 rounded-lg px-4 py-2.5 text-sm data-[state=active]:bg-background data-[state=active]:shadow-sm">
                        <TrendingUp class="h-4 w-4" />
                        Forecast
                    </TabsTrigger>
                </TabsList>
                </div>

                <TabsContent value="overview" class="mt-4 sm:mt-6">
                    <SalesTrendChart :data="salesTrend" />
                </TabsContent>

                <TabsContent value="products" class="mt-4 sm:mt-6">
                    <TopProductsChart :data="topProducts" />
                </TabsContent>

                <TabsContent value="payments" class="mt-4 sm:mt-6">
                    <PaymentBreakdownChart :data="paymentBreakdown" />
                </TabsContent>

                <TabsContent value="team" class="mt-4 sm:mt-6">
                    <OperatorTable :data="operatorPerformance" />
                </TabsContent>

                <TabsContent v-if="branches.length > 1" value="branches" class="mt-4 sm:mt-6">
                    <BranchComparisonChart :data="branchComparison" />
                </TabsContent>

                <TabsContent value="inventory" class="mt-4 sm:mt-6">
                    <InventoryReportChart :data="inventoryReport" />
                </TabsContent>

                <TabsContent value="tax" class="mt-4 sm:mt-6">
                    <TaxReportChart :data="taxReport" />
                </TabsContent>

                <TabsContent value="forecast" class="mt-4 sm:mt-6">
                    <ForecastChart :data="forecast" />
                </TabsContent>
            </Tabs>
        </div>
    </TenantLayout>
</template>
