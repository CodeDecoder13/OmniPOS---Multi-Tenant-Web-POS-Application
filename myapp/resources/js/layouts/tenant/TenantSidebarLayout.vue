<script setup lang="ts">
import AppContent from '@/components/AppContent.vue';
import AppShell from '@/components/AppShell.vue';
import AppSidebarHeader from '@/components/AppSidebarHeader.vue';
import BrandFooterCredit from '@/components/BrandFooterCredit.vue';
import FlashMessage from '@/components/FlashMessage.vue';
import OmniChat from '@/components/OmniChat.vue';
import TenantSidebar from '@/components/TenantSidebar.vue';
import type { BreadcrumbItem } from '@/types';

type Props = {
    breadcrumbs?: BreadcrumbItem[];
};

withDefaults(defineProps<Props>(), {
    breadcrumbs: () => [],
});
</script>

<template>
    <AppShell variant="sidebar">
        <TenantSidebar />
        <AppContent variant="sidebar" class="overflow-x-hidden">
            <AppSidebarHeader :breadcrumbs="breadcrumbs" />
            <FlashMessage />
            <slot />
            <BrandFooterCredit class="py-4" />
        </AppContent>
    </AppShell>
    <OmniChat />
</template>
