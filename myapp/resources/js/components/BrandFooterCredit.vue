<script setup lang="ts">
import { useBrand } from '@/composables/useBrand';

const brand = useBrand();
</script>

<template>
    <p class="text-center text-xs text-muted-foreground">
        {{ brand.footerCredit }}
    </p>
</template>
