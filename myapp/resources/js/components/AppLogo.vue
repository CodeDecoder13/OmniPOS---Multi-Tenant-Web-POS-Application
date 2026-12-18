<script setup lang="ts">
import BrandMark from '@/components/BrandMark.vue';
import { useBrand } from '@/composables/useBrand';

const brand = useBrand();
</script>

<template>
    <BrandMark class="size-8" />
    <div class="ml-1 grid flex-1 text-left text-sm">
        <span class="mb-0.5 truncate leading-tight font-semibold">{{
            brand.name
        }}</span>
    </div>
</template>
