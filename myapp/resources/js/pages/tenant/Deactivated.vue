<script setup lang="ts">
import { ShieldX } from 'lucide-vue-next';
import BrandFooterCredit from '@/components/BrandFooterCredit.vue';
import BrandMark from '@/components/BrandMark.vue';
import BrandWordmark from '@/components/BrandWordmark.vue';
import { useBrand } from '@/composables/useBrand';

const brand = useBrand();

defineProps<{
    tenantName: string;
}>();
</script>

<template>
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-gradient-to-br from-brand-50 to-brand-100 dark:from-gray-950 dark:to-gray-900">
        <div class="flex w-full max-w-md flex-col items-center gap-6 px-4">
            <!-- Logo -->
            <div class="flex items-center gap-3">
                <BrandMark class="h-10 w-10 text-xl" />
                <BrandWordmark class="text-2xl  tracking-tight text-brand-600 dark:text-brand-400" />
            </div>

            <!-- Card -->
            <div class="w-full rounded-xl border border-gray-200 bg-white p-8 text-center shadow-lg dark:border-gray-800 dark:bg-gray-900">
                <!-- Icon -->
                <div class="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-red-100 dark:bg-red-900/30">
                    <ShieldX class="h-8 w-8 text-red-600 dark:text-red-400" />
                </div>

                <!-- Heading -->
                <h1 class="mb-2 text-xl font-semibold text-gray-900 dark:text-gray-100">Account Deactivated</h1>

                <!-- Body -->
                <p class="mb-6 text-sm leading-relaxed text-gray-600 dark:text-gray-400">
                    Your organization <strong class="font-medium text-gray-900 dark:text-gray-100">{{ tenantName }}</strong>
                    has been deactivated. Please contact the {{ brand.name }} support team for assistance.
                </p>

                <!-- Support email -->
                <a
                    :href="`mailto:${brand.supportEmail}`"
                    class="mb-6 inline-block text-sm font-medium text-brand-600 hover:text-brand-700 dark:text-brand-400 dark:hover:text-brand-300"
                >
                    {{ brand.supportEmail }}
                </a>

                <!-- Divider -->
                <div class="my-6 border-t border-gray-200 dark:border-gray-800"></div>

                <!-- Dashboard link -->
                <a
                    href="/dashboard"
                    class="inline-flex items-center justify-center rounded-lg bg-brand-600 px-6 py-2.5 text-sm font-medium text-white transition-colors hover:bg-brand-700 dark:bg-brand-500 dark:hover:bg-brand-600"
                >
                    Go to Dashboard
                </a>
            </div>
            <BrandFooterCredit />
        </div>
    </div>
</template>
