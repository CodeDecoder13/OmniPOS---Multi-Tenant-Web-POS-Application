import type { Order, OrderStatus, Payment, PaymentMethod, PaymentStatus } from '@/types';

export const paymentMethodLabels: Record<string, string> = {
    cash: 'Cash',
    card: 'Card',
    e_wallet: 'E-Wallet',
    bank_transfer: 'Bank Transfer',
    online: 'Online',
    other: 'Other',
    cod: 'Cash on Delivery',
    gcash: 'GCash',
    maya: 'Maya',
    socialpay: 'SocialPay',
};

export function paymentMethodLabel(method: PaymentMethod | string | null | undefined): string {
    if (!method) {
return 'Not recorded';
}

    return paymentMethodLabels[method] ?? method.replace(/_/g, ' ');
}

export type PaymentTone = 'paid' | 'unpaid' | 'failed' | 'refunded' | 'none';

export interface PaymentSummary {
    tone: PaymentTone;
    label: string;
    method: string;
    methodKey: string | null;
    detail: string;
}

/** What the order's money situation is, in words the cashier can act on. */
export function paymentSummary(order: Pick<Order, 'status' | 'payments'>): PaymentSummary {
    const payment: Payment | undefined = order.payments?.[0];

    if (!payment) {
        return { tone: 'none', label: 'No payment', method: 'Not recorded', methodKey: null, detail: 'No payment has been recorded for this order' };
    }

    const method = paymentMethodLabel(payment.method);
    const status: PaymentStatus = payment.status;
    const voided = (order.status as OrderStatus) === 'voided';

    if (status === 'completed') {
return { tone: 'paid', label: 'Paid', method, methodKey: payment.method, detail: 'Payment received' };
}

    if (status === 'refunded') {
return { tone: 'refunded', label: 'Refunded', method, methodKey: payment.method, detail: 'Payment returned to the buyer' };
}

    if (status === 'failed') {
return { tone: 'failed', label: 'Failed', method, methodKey: payment.method, detail: 'The payment did not go through' };
}

    if (voided) {
return { tone: 'none', label: 'Not collected', method, methodKey: payment.method, detail: 'The order was voided before payment' };
}

    const cod = payment.method === 'cod';

    return { tone: 'unpaid', label: cod ? 'Pay on delivery' : 'Awaiting payment', method, methodKey: payment.method, detail: cod ? 'Collect cash when the parcel is delivered' : 'Waiting for the buyer to pay' };
}

export const paymentToneClass: Record<PaymentTone, string> = {
    paid: 'bg-brand-50 text-brand-700 ring-brand-200 dark:bg-brand-900/30 dark:text-brand-300 dark:ring-brand-800',
    unpaid: 'bg-amber-50 text-amber-800 ring-amber-200 dark:bg-amber-900/30 dark:text-amber-300 dark:ring-amber-800',
    failed: 'bg-red-50 text-red-700 ring-red-200 dark:bg-red-900/30 dark:text-red-300 dark:ring-red-800',
    refunded: 'bg-brand-50 text-brand-700 ring-brand-200 dark:bg-brand-900/30 dark:text-brand-300 dark:ring-brand-800',
    none: 'bg-gray-100 text-gray-600 ring-gray-200 dark:bg-gray-800/60 dark:text-gray-300 dark:ring-gray-700',
};

export const statusMeta: Record<string, { label: string; pill: string; dot: string }> = {
    pending: { label: 'Pending', pill: 'bg-amber-50 text-amber-800 ring-amber-200 dark:bg-amber-900/30 dark:text-amber-300 dark:ring-amber-800', dot: 'bg-amber-500' },
    completed: { label: 'Completed', pill: 'bg-brand-50 text-brand-700 ring-brand-200 dark:bg-brand-900/30 dark:text-brand-300 dark:ring-brand-800', dot: 'bg-brand-500' },
    voided: { label: 'Voided', pill: 'bg-red-50 text-red-700 ring-red-200 dark:bg-red-900/30 dark:text-red-300 dark:ring-red-800', dot: 'bg-red-500' },
    refunded: { label: 'Refunded', pill: 'bg-brand-50 text-brand-700 ring-brand-200 dark:bg-brand-900/30 dark:text-brand-300 dark:ring-brand-800', dot: 'bg-brand-500' },
};

export function isOnlineOrder(order: Pick<Order, 'channel' | 'notes'>): boolean {
    return order.channel === 'sociamart' || (order.notes ?? '').startsWith('SociaMart online order');
}

export function initials(name: string | null | undefined): string {
    const parts = (name ?? '').trim().split(/\s+/).filter(Boolean);

    if (!parts.length) {
return 'W';
}

    return (parts[0][0] + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase();
}

/** Steps shown on the order page. Returns the index reached and whether the flow ended early. */
export function orderTimeline(order: Pick<Order, 'status' | 'payments' | 'refunded_amount'>) {
    const pay = paymentSummary(order);
    const steps = ['Placed', 'Payment', 'Completed'];

    if (order.status === 'voided') {
return { steps: ['Placed', 'Voided'], reached: 1, ended: 'voided' as const };
}

    if (order.status === 'refunded' || Number(order.refunded_amount) > 0) {
return { steps: ['Placed', 'Completed', 'Refunded'], reached: 2, ended: 'refunded' as const };
}

    if (order.status === 'completed') {
return { steps, reached: 2, ended: null };
}

    return { steps, reached: pay.tone === 'paid' ? 1 : 0, ended: null };
}
