<script setup lang="ts">
import { computed } from 'vue';

/** One status-to-color map for orders, purchase orders, transfers, tables and users. */
const props = defineProps<{ status: string; label?: string }>();

const tones: Record<string, string> = {
    success: 'bg-brand-100 text-brand-700 dark:bg-brand-900/30 dark:text-brand-400',
    warning: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    danger: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
    info: 'bg-brand-100 text-brand-700 dark:bg-brand-900/30 dark:text-brand-400',
    accent: 'bg-brand-100 text-brand-700 dark:bg-brand-900/30 dark:text-brand-400',
    neutral: 'bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-300',
};

const toneFor: Record<string, keyof typeof tones> = {
    completed: 'success', received: 'success', active: 'success', available: 'success', ready: 'success', served: 'success',
    pending: 'warning', draft: 'neutral', partial: 'warning', in_transit: 'info', sent: 'info', preparing: 'info', occupied: 'warning',
    voided: 'danger', cancelled: 'danger', inactive: 'neutral',
    refunded: 'accent',
    booked: 'info', arrived: 'warning', in_service: 'accent', no_show: 'danger',
};

const text = computed(() => props.label ?? props.status.replace(/_/g, ' ').replace(/^\w/, (c) => c.toUpperCase()));
</script>

<template>
    <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium" :class="tones[toneFor[status] ?? 'neutral']">{{ text }}</span>
</template>
