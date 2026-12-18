<script setup lang="ts">
// PLACEHOLDER logo mark: a rounded square with the brand initial. Replace with the real SociaMart logo
// (see docs/branding.md). Size it with classes, for example class="h-9 w-9".
import { useBrand } from '@/composables/useBrand';

const brand = useBrand();
const initial = () => (brand.company ?? 'S').charAt(0);
</script>

<template>
    <div
        class="flex shrink-0 items-center justify-center rounded-lg bg-brand-600 font-bold text-white"
        aria-hidden="true"
    >
        <span class="leading-none">{{ initial() }}</span>
    </div>
</template>
