<script setup lang="ts">
import { computed } from 'vue';
import { statusMeta } from '@/lib/orderPresentation';

const props = defineProps<{ status: string }>();
const meta = computed(() => statusMeta[props.status] ?? { label: props.status, pill: 'bg-slate-100 text-slate-600 ring-slate-200', dot: 'bg-slate-400' });
</script>

<template>
    <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold ring-1 ring-inset" :class="meta.pill">
        <span class="h-1.5 w-1.5 rounded-full" :class="meta.dot" aria-hidden="true" />
        {{ meta.label }}
    </span>
</template>
