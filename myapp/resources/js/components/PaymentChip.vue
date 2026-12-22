<script setup lang="ts">
import { computed } from 'vue';
import { paymentSummary, paymentToneClass } from '@/lib/orderPresentation';
import type { Order } from '@/types';

const props = defineProps<{ order: Pick<Order, 'status' | 'payments'> }>();
const summary = computed(() => paymentSummary(props.order));
</script>

<template>
    <div class="flex flex-col items-start gap-1">
        <span class="text-xs font-medium text-foreground">{{ summary.method }}</span>
        <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-semibold ring-1 ring-inset" :class="paymentToneClass[summary.tone]" :title="summary.detail">
            {{ summary.label }}
        </span>
    </div>
</template>
