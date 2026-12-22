<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { ArrowLeft, Banknote, Check, Copy, CreditCard, Globe2, ImageOff, Mail, Package, Phone, Printer, Store, StickyNote, User, XCircle } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import InfoTip from '@/components/InfoTip.vue';
import OrderStatusPill from '@/components/OrderStatusPill.vue';
import type { ReceiptData } from '@/components/ReceiptTemplate.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useCurrency } from '@/composables/useCurrency';
import { usePermissions } from '@/composables/usePermissions';
import { usePrinter } from '@/composables/usePrinter';
import { useTenant } from '@/composables/useTenant';
import TenantLayout from '@/layouts/TenantLayout.vue';
import { initials, isOnlineOrder, orderTimeline, paymentSummary, paymentToneClass } from '@/lib/orderPresentation';
import type { Order } from '@/types';

const props = defineProps<{
    order: Order;
}>();

const { tenantUrl } = useTenant();
const { can } = usePermissions();
const { printReceipt: doPrintReceipt } = usePrinter();
const { formatCurrency } = useCurrency();
const page = usePage();

const voidDialog = ref(false);
const voiding = ref(false);
const voidReason = ref('');

// Receipt sharing
const emailDialog = ref(false);
const emailAddress = ref('');
const sendingEmail = ref(false);
const emailSent = ref(false);
const receiptLink = ref('');
const linkCopied = ref(false);

async function sendReceiptEmail() {
    sendingEmail.value = true;

    try {
        await axios.post(tenantUrl(`orders/${props.order.id}/receipt/email`), { email: emailAddress.value });
        emailSent.value = true;
        setTimeout(() => {
            emailDialog.value = false;
            emailSent.value = false;
            emailAddress.value = '';
        }, 2000);
    } catch {
        // handled by axios interceptor
    } finally {
        sendingEmail.value = false;
    }
}

async function copyReceiptLink() {
    try {
        const { data } = await axios.get(tenantUrl(`orders/${props.order.id}/receipt/link`));
        receiptLink.value = data.url;
        await navigator.clipboard.writeText(data.url);
        linkCopied.value = true;
        setTimeout(() => {
 linkCopied.value = false; 
}, 2000);
    } catch {
        // handled by axios interceptor
    }
}

function voidOrder() {
    voiding.value = true;
    router.post(tenantUrl(`orders/${props.order.id}/void`), { void_reason: voidReason.value }, {
        onFinish: () => {
            voiding.value = false;
            voidDialog.value = false;
            voidReason.value = '';
        },
    });
}

function printReceipt() {
    const o = props.order;
    const tenant = page.props.tenant as any;
    const payment = o.payments?.[0];
    const receiptData: ReceiptData = {
        storeName: tenant?.settings?.store_name || tenant?.name || 'Store',
        storeAddress: tenant?.settings?.store_address,
        storePhone: tenant?.settings?.store_phone,
        receiptHeader: tenant?.settings?.receipt_header,
        receiptFooter: tenant?.settings?.receipt_footer,
        orderNumber: o.order_number,
        dateTime: formatDate(o.created_at),
        cashier: o.creator?.name ?? 'Cashier',
        customer: o.customer?.name ?? null,
        items: (o.items ?? []).map(item => ({
            name: item.product_name,
            quantity: item.quantity,
            price: Number(item.product_price),
            subtotal: Number(item.subtotal),
            staff: staffLabel(item),
        })),
        subtotal: Number(o.subtotal),
        discount: Number(o.discount_amount) > 0 ? Number(o.discount_amount) : undefined,
        tax: Number(o.tax_amount) > 0 ? Number(o.tax_amount) : undefined,
        total: Number(o.total),
        tableName: o.table?.name ?? null,
        paymentMethod: payment?.method,
        amountTendered: payment?.amount_tendered ? Number(payment.amount_tendered) : undefined,
        change: payment?.change_amount ? Number(payment.change_amount) : undefined,
        referenceNumber: payment?.reference_number ?? null,
        orderType: o.order_type === 'take_out' ? 'TAKE OUT' : 'DINE IN',
    };
    doPrintReceipt(receiptData, true, {
        logoUrl: tenant?.settings?.receipt_logo_url ?? null,
        showAddress: tenant?.settings?.receipt_show_address !== false,
        showPhone: tenant?.settings?.receipt_show_phone !== false,
        showCustomer: tenant?.settings?.receipt_show_customer !== false,
        showTable: tenant?.settings?.receipt_show_table !== false,
        showOrderType: tenant?.settings?.receipt_show_order_type !== false,
        showTaxBreakdown: tenant?.settings?.receipt_show_tax_breakdown !== false,
        thankYouMessage: (tenant?.settings?.receipt_thank_you_message as string) ?? '',
        width: (tenant?.settings?.receipt_width as '58mm' | '80mm') ?? '80mm',
    });
}

// "Maria" or "Maria & Ana" when the line had an assistant; null when nobody was credited.
function staffLabel(item: any): string | null {
    if (!item.staff) {
return null;
}

    return item.assistant ? `${item.staff.name} & ${item.assistant.name}` : item.staff.name;
}

function formatDate(date: string) {
    return new Date(date).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric', hour: '2-digit', minute: '2-digit' });
}


function formatDateTime(date: string | null | undefined) {
    return date ? formatDate(date) : '—';
}

const summary = computed(() => paymentSummary(props.order));
const timeline = computed(() => orderTimeline(props.order));
const online = computed(() => isOnlineOrder(props.order));
const payment = computed(() => props.order.payments?.[0] ?? null);
const shipping = computed(() => Number(props.order.shipping_amount ?? 0));
const unitCount = computed(() => (props.order.items ?? []).reduce((n, i) => n + Number(i.quantity), 0));
const outstanding = computed(() => (summary.value.tone === 'unpaid' ? Number(props.order.total) : 0));

const breadcrumbs = [
    { title: 'Orders', href: tenantUrl('orders') },
    { title: props.order.order_number, href: tenantUrl(`orders/${props.order.id}`) },
];
</script>

<template>
    <TenantLayout :breadcrumbs="breadcrumbs">
        <div class="mx-auto max-w-6xl space-y-6 p-4 pb-28 sm:p-6 sm:pb-28">
            <!-- Header -->
            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                <div class="flex items-start gap-3">
                    <Button variant="outline" size="icon" as-child class="mt-1 shrink-0">
                        <Link :href="tenantUrl('orders')" aria-label="Go back"><ArrowLeft class="h-4 w-4" /></Link>
                    </Button>
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <h1 class="font-mono text-2xl font-bold tracking-tight">{{ order.order_number }}</h1>
                            <OrderStatusPill :status="order.status" />
                            <span v-if="online" class="inline-flex items-center gap-1 rounded-full bg-violet-50 px-2.5 py-1 text-xs font-semibold text-violet-700 ring-1 ring-inset ring-violet-200 dark:bg-violet-900/30 dark:text-violet-300 dark:ring-violet-800"><Globe2 class="h-3.5 w-3.5" />SociaMart online order</span>
                        </div>
                        <p class="mt-1 text-sm text-muted-foreground">Placed {{ formatDate(order.created_at) }} · {{ unitCount }} {{ unitCount === 1 ? 'item' : 'items' }}</p>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Button variant="outline" size="sm" @click="printReceipt"><Printer class="mr-2 h-4 w-4" />Print</Button>
                    <Button v-if="order.receipt_token" variant="outline" size="sm" @click="emailDialog = true"><Mail class="mr-2 h-4 w-4" />Email</Button>
                    <Button v-if="order.receipt_token" variant="outline" size="sm" @click="copyReceiptLink"><Copy class="mr-2 h-4 w-4" />{{ linkCopied ? 'Copied!' : 'Copy Link' }}</Button>
                    <Button v-if="can('pos.void') && order.status === 'completed' && Number(order.refunded_amount) < Number(order.total)" variant="outline" size="sm" as-child>
                        <Link :href="tenantUrl(`orders/${order.id}/refund`)">Refund</Link>
                    </Button>
                    <InfoTip v-if="can('pos.void') && order.status === 'completed'" label="About refunds" text="Returns money for some or all items. The sale stays on record." />
                    <Button v-if="can('pos.void') && order.status === 'completed' && Number(order.refunded_amount) <= 0" variant="destructive" size="sm" @click="voidDialog = true">Void Order</Button>
                    <InfoTip v-if="can('pos.void') && order.status === 'completed' && Number(order.refunded_amount) <= 0" label="About voiding" text="Cancels the whole sale and returns stock. Use it for mistakes made today." />
                </div>
            </div>

            <!-- Progress -->
            <ol class="flex items-center rounded-2xl border bg-card p-4 shadow-sm sm:p-5" aria-label="Order progress">
                <li v-for="(step, i) in timeline.steps" :key="step" class="flex items-center" :class="i < timeline.steps.length - 1 ? 'flex-1' : ''">
                    <div class="flex flex-col items-center gap-1.5 text-center">
                        <span
                            class="flex h-8 w-8 items-center justify-center rounded-full text-xs font-bold ring-4 ring-card transition-colors"
                            :class="i <= timeline.reached
                                ? (timeline.ended === 'voided' && i === timeline.reached ? 'bg-red-500 text-white' : timeline.ended === 'refunded' && i === timeline.reached ? 'bg-blue-500 text-white' : 'bg-emerald-500 text-white')
                                : 'bg-muted text-muted-foreground'"
                        >
                            <XCircle v-if="timeline.ended === 'voided' && i === timeline.reached" class="h-4 w-4" />
                            <Check v-else-if="i <= timeline.reached" class="h-4 w-4" />
                            <span v-else>{{ i + 1 }}</span>
                        </span>
                        <span class="text-xs font-medium" :class="i <= timeline.reached ? 'text-foreground' : 'text-muted-foreground'">{{ step === 'Payment' && i <= timeline.reached ? 'Paid' : step }}</span>
                    </div>
                    <div v-if="i < timeline.steps.length - 1" class="mx-2 mb-5 h-0.5 flex-1 rounded-full sm:mx-4" :class="i < timeline.reached ? 'bg-emerald-500' : 'bg-muted'" />
                </li>
            </ol>

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
                <!-- Left: items, totals, notes -->
                <div class="space-y-6 lg:col-span-2">
                    <section class="overflow-hidden rounded-2xl border bg-card shadow-sm">
                        <header class="flex items-center justify-between border-b bg-muted/30 px-5 py-3.5">
                            <h2 class="flex items-center gap-2 text-sm font-semibold"><Package class="h-4 w-4 text-muted-foreground" />Items</h2>
                            <span class="text-xs text-muted-foreground">{{ order.items?.length ?? 0 }} {{ (order.items?.length ?? 0) === 1 ? 'product' : 'products' }}</span>
                        </header>
                        <ul class="divide-y">
                            <li v-for="item in order.items" :key="item.id" class="flex items-center gap-4 px-5 py-4 transition-colors hover:bg-muted/20">
                                <div class="h-16 w-16 shrink-0 overflow-hidden rounded-xl border bg-muted">
                                    <img v-if="item.product?.image_url" :src="item.product.image_url" :alt="item.product_name" class="h-full w-full object-cover" loading="lazy" />
                                    <div v-else class="flex h-full w-full items-center justify-center text-muted-foreground"><ImageOff class="h-5 w-5" /></div>
                                </div>
                                <div class="min-w-0 flex-1">
                                    <p class="font-medium leading-snug">{{ item.product_name }}</p>
                                    <p class="mt-0.5 text-sm text-muted-foreground tabular-nums">{{ formatCurrency(item.product_price) }} × {{ item.quantity }}</p>
                                    <p v-if="staffLabel(item)" class="mt-0.5 text-xs text-muted-foreground">with {{ staffLabel(item) }}</p>
                                    <p v-if="item.notes" class="mt-0.5 text-xs italic text-muted-foreground">Note: {{ item.notes }}</p>
                                </div>
                                <p class="shrink-0 text-base font-semibold tabular-nums">{{ formatCurrency(item.subtotal) }}</p>
                            </li>
                        </ul>
                        <div class="space-y-2 border-t bg-muted/20 px-5 py-4 text-sm">
                            <div class="flex justify-between"><span class="text-muted-foreground">Subtotal</span><span class="tabular-nums">{{ formatCurrency(order.subtotal) }}</span></div>
                            <div v-if="shipping > 0" class="flex justify-between"><span class="text-muted-foreground">Shipping fee</span><span class="tabular-nums">{{ formatCurrency(shipping) }}</span></div>
                            <div v-if="Number(order.discount_amount) > 0" class="flex justify-between text-emerald-600 dark:text-emerald-400">
                                <span>Discount <span v-if="order.discount_type === 'percentage'" class="text-xs">({{ order.discount_amount }}%)</span></span>
                                <span class="tabular-nums">-{{ formatCurrency(order.discount_amount) }}</span>
                            </div>
                            <div v-if="Number(order.tax_amount) > 0" class="flex justify-between"><span class="text-muted-foreground">Tax</span><span class="tabular-nums">{{ formatCurrency(order.tax_amount) }}</span></div>
                            <div class="flex items-center justify-between border-t pt-3 text-lg font-bold"><span>Total</span><span class="tabular-nums">{{ formatCurrency(order.total) }}</span></div>
                        </div>
                    </section>

                    <!-- Void Details -->
                    <section v-if="order.status === 'voided'" class="space-y-2 rounded-2xl border border-destructive/50 bg-destructive/5 p-5">
                        <h3 class="text-sm font-semibold text-destructive">Void Details</h3>
                        <div class="space-y-1 text-sm">
                            <div v-if="order.notes?.startsWith('SociaMart online order')" class="flex justify-between"><span class="text-muted-foreground">Voided</span><span>Voided on SociaMart</span></div>
                            <template v-else>
                                <div v-if="order.voided_by_user?.name" class="flex justify-between"><span class="text-muted-foreground">Voided by</span><span>{{ order.voided_by_user.name }}</span></div>
                                <div v-if="order.voided_at" class="flex justify-between"><span class="text-muted-foreground">Voided at</span><span>{{ formatDateTime(order.voided_at) }}</span></div>
                            </template>
                            <div v-if="order.void_reason"><span class="text-muted-foreground">Reason</span><p class="mt-1">{{ order.void_reason }}</p></div>
                        </div>
                    </section>

                    <!-- Refund Details -->
                    <section v-if="order.refunds && order.refunds.length > 0" class="space-y-3 rounded-2xl border border-orange-500/50 bg-orange-500/5 p-5">
                        <h3 class="text-sm font-semibold text-orange-600">Refund History</h3>
                        <div v-for="refund in order.refunds" :key="refund.id" class="space-y-1 border-b pb-2 text-sm last:border-0 last:pb-0">
                            <div class="flex justify-between"><span class="font-medium">{{ refund.refund_number }}</span><span class="font-medium text-orange-600">-{{ formatCurrency(refund.amount) }}</span></div>
                            <div class="flex justify-between text-muted-foreground"><span>{{ refund.type === 'full' ? 'Full Refund' : 'Partial Refund' }}</span><span>{{ formatDate(refund.created_at) }}</span></div>
                            <p v-if="refund.reason" class="text-muted-foreground">{{ refund.reason }}</p>
                        </div>
                        <div class="flex justify-between border-t pt-1 text-sm font-medium"><span>Total Refunded</span><span class="text-orange-600">{{ formatCurrency(order.refunded_amount) }}</span></div>
                    </section>

                    <section v-if="order.notes" class="rounded-2xl border bg-card p-5 shadow-sm">
                        <h3 class="mb-1 flex items-center gap-2 text-sm font-semibold"><StickyNote class="h-4 w-4 text-muted-foreground" />Notes</h3>
                        <p class="text-sm text-muted-foreground">{{ order.notes }}</p>
                    </section>
                </div>

                <!-- Right: payment, customer, order info -->
                <aside class="space-y-6">
                    <section class="overflow-hidden rounded-2xl border bg-card shadow-sm" data-testid="payment-card">
                        <header class="flex items-center justify-between border-b px-5 py-3.5">
                            <h2 class="flex items-center gap-2 text-sm font-semibold"><CreditCard class="h-4 w-4 text-muted-foreground" />Payment</h2>
                            <span class="inline-flex items-center rounded-full px-2.5 py-1 text-xs font-semibold ring-1 ring-inset" :class="paymentToneClass[summary.tone]" data-testid="payment-status">{{ summary.label }}</span>
                        </header>
                        <div class="space-y-4 p-5">
                            <div class="flex items-center gap-3">
                                <span class="flex h-11 w-11 items-center justify-center rounded-xl bg-brand-100 text-brand-700 dark:bg-brand-900/40 dark:text-brand-200"><Banknote class="h-5 w-5" /></span>
                                <div>
                                    <p class="text-xs text-muted-foreground">Method</p>
                                    <p class="font-semibold" data-testid="payment-method">{{ summary.method }}</p>
                                </div>
                            </div>
                            <div v-if="outstanding > 0" class="rounded-xl bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-inset ring-amber-200 dark:bg-amber-900/20 dark:text-amber-200 dark:ring-amber-800">
                                <p class="font-semibold">{{ formatCurrency(outstanding) }} still to collect</p>
                                <p class="mt-0.5 text-xs opacity-80">{{ summary.detail }}</p>
                            </div>
                            <p v-else class="text-sm text-muted-foreground">{{ summary.detail }}</p>
                            <dl class="space-y-2 text-sm">
                                <div class="flex justify-between gap-3"><dt class="text-muted-foreground">Amount</dt><dd class="font-semibold tabular-nums">{{ formatCurrency(payment?.amount ?? order.total) }}</dd></div>
                                <div class="flex justify-between gap-3"><dt class="text-muted-foreground">Paid on</dt><dd>{{ payment?.paid_at ? formatDate(payment.paid_at) : summary.tone === 'paid' ? formatDate(payment?.created_at ?? order.created_at) : 'Not yet paid' }}</dd></div>
                                <div v-if="payment?.reference_number" class="flex justify-between gap-3"><dt class="text-muted-foreground">Reference</dt><dd class="break-all font-mono text-xs">{{ payment.reference_number }}</dd></div>
                                <div v-if="payment?.amount_tendered" class="flex justify-between gap-3"><dt class="text-muted-foreground">Tendered</dt><dd class="tabular-nums">{{ formatCurrency(payment.amount_tendered) }}</dd></div>
                                <div v-if="payment?.change_amount && Number(payment.change_amount) > 0" class="flex justify-between gap-3"><dt class="text-muted-foreground">Change</dt><dd class="tabular-nums">{{ formatCurrency(payment.change_amount) }}</dd></div>
                            </dl>
                        </div>
                    </section>

                    <section class="rounded-2xl border bg-card p-5 shadow-sm">
                        <h2 class="mb-3 flex items-center gap-2 text-sm font-semibold"><User class="h-4 w-4 text-muted-foreground" />Customer</h2>
                        <div class="flex items-center gap-3">
                            <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-brand-100 text-sm font-bold text-brand-700 dark:bg-brand-900/40 dark:text-brand-200">{{ initials(order.customer?.name) }}</span>
                            <div class="min-w-0 text-sm">
                                <p class="truncate font-semibold">{{ order.customer?.name ?? 'Walk-in Customer' }}</p>
                                <p v-if="order.customer?.email" class="flex items-center gap-1.5 truncate text-muted-foreground"><Mail class="h-3.5 w-3.5 shrink-0" />{{ order.customer.email }}</p>
                                <p v-if="order.customer?.phone" class="flex items-center gap-1.5 text-muted-foreground"><Phone class="h-3.5 w-3.5 shrink-0" />{{ order.customer.phone }}</p>
                            </div>
                        </div>
                    </section>

                    <section class="rounded-2xl border bg-card p-5 shadow-sm">
                        <h2 class="mb-3 flex items-center gap-2 text-sm font-semibold"><Store class="h-4 w-4 text-muted-foreground" />Order info</h2>
                        <dl class="space-y-2 text-sm">
                            <div class="flex justify-between gap-3"><dt class="text-muted-foreground">Channel</dt><dd>{{ online ? 'SociaMart online' : 'In-store' }}</dd></div>
                            <div class="flex justify-between gap-3"><dt class="text-muted-foreground">Branch</dt><dd>{{ order.branch?.name ?? '—' }}</dd></div>
                            <div v-if="!online" class="flex justify-between gap-3"><dt class="text-muted-foreground">Cashier</dt><dd>{{ order.creator?.name ?? '—' }}</dd></div>
                            <div v-if="!online" class="flex justify-between gap-3"><dt class="text-muted-foreground">Type</dt><dd>{{ order.order_type === 'take_out' ? 'Take out' : 'Dine in' }}</dd></div>
                            <div v-if="order.table" class="flex justify-between gap-3"><dt class="text-muted-foreground">Table</dt><dd>{{ order.table.name }}</dd></div>
                        </dl>
                    </section>
                </aside>
            </div>
        </div>


        <!-- Email Receipt Dialog -->
        <Dialog v-model:open="emailDialog">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Email Receipt</DialogTitle>
                    <DialogDescription>Send a receipt for {{ order.order_number }} to an email address.</DialogDescription>
                </DialogHeader>
                <div class="space-y-2 py-2">
                    <Label for="receipt-email">Email Address</Label>
                    <Input id="receipt-email" v-model="emailAddress" type="email" placeholder="customer@example.com" />
                </div>
                <DialogFooter>
                    <Button variant="outline" @click="emailDialog = false">Cancel</Button>
                    <Button :disabled="sendingEmail || !emailAddress.trim() || emailSent" @click="sendReceiptEmail">
                        {{ emailSent ? 'Sent!' : sendingEmail ? 'Sending...' : 'Send' }}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <!-- Void Confirmation Dialog -->
        <Dialog v-model:open="voidDialog">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Void Order</DialogTitle>
                    <DialogDescription>
                        Are you sure you want to void order {{ order.order_number }}? This action cannot be undone.
                    </DialogDescription>
                </DialogHeader>
                <div class="space-y-2 py-2">
                    <Label for="void-reason">Reason for voiding</Label>
                    <Textarea id="void-reason" v-model="voidReason" placeholder="Enter reason for voiding this order..." rows="3" />
                </div>
                <DialogFooter>
                    <Button variant="outline" @click="voidDialog = false">Cancel</Button>
                    <Button variant="destructive" :disabled="voiding || !voidReason.trim()" @click="voidOrder">
                        {{ voiding ? 'Voiding...' : 'Void Order' }}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </TenantLayout>
</template>
