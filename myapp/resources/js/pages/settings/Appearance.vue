<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import { Check } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { Monitor, Moon, Palette, Sun } from 'lucide-vue-next';
import AppearanceTabs from '@/components/AppearanceTabs.vue';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import TenantLayout from '@/layouts/TenantLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { edit } from '@/routes/appearance';
import type { BreadcrumbItem } from '@/types';
import type { Palette as PaletteName } from '@/types/ui';

const breadcrumbItems: BreadcrumbItem[] = [
    {
        title: 'Appearance settings',
        href: edit(),
    },
];

// SMART-63: personal colour palette, saved on the user's account so it follows them across devices.
const palettes: { value: PaletteName; label: string; swatches: string[] }[] = [
    { value: 'green', label: 'SociaMart Green', swatches: ['#1b9e4b', '#26a85b', '#d7f3e1'] },
    { value: 'green-dark', label: 'SociaMart Green Dark', swatches: ['#176b3c', '#2f8452', '#d6ebdd'] },
    { value: 'brown', label: 'SociaMart Brown', swatches: ['#7f5330', '#9a6a40', '#f1e6da'] },
];
const page = usePage();
const saved = computed<PaletteName>(() => (page.props.auth as { user?: { color_palette?: PaletteName } })?.user?.color_palette ?? 'green');
const saving = ref(false);

function choosePalette(value: PaletteName) {
    if (saving.value || value === saved.value) return;
    document.documentElement.dataset.palette = value;
    saving.value = true;
    router.patch('/settings/palette', { palette: value }, {
        preserveScroll: true,
        onError: () => {
            document.documentElement.dataset.palette = saved.value;
        },
        onFinish: () => {
            saving.value = false;
        },
    });
}
</script>

<template>
    <TenantLayout :breadcrumbs="breadcrumbItems">
        <Head title="Appearance settings" />

        <h1 class="sr-only">Appearance settings</h1>

        <SettingsLayout>
            <!-- Theme Card -->
            <Card>
                <CardHeader>
                    <div class="flex items-center gap-3">
                        <div class="flex h-9 w-9 items-center justify-center rounded-lg bg-primary/10">
                            <Palette class="h-4.5 w-4.5 text-primary" />
                        </div>
                        <div>
                            <CardTitle class="text-base">Theme</CardTitle>
                            <CardDescription>Choose how the app looks to you</CardDescription>
                        </div>
                    </div>
                </CardHeader>
                <CardContent>
                    <AppearanceTabs />
                </CardContent>
            </Card>

            <!-- Palette Card -->
            <Card data-testid="palette-card">
                <CardHeader>
                    <CardTitle class="text-base">Color palette</CardTitle>
                    <CardDescription>Your personal colors. This only changes how the POS looks to you.</CardDescription>
                </CardHeader>
                <CardContent>
                    <div class="grid gap-3 sm:grid-cols-3" role="radiogroup" aria-label="Color palette">
                        <button
                            v-for="p in palettes"
                            :key="p.value"
                            type="button"
                            role="radio"
                            :aria-checked="saved === p.value"
                            :data-palette-option="p.value"
                            :disabled="saving"
                            class="flex items-center justify-between gap-3 rounded-lg border p-3 text-left transition-colors hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-60"
                            :class="saved === p.value ? 'border-primary ring-1 ring-primary' : 'border-border'"
                            @click="choosePalette(p.value)"
                        >
                            <span>
                                <span class="block text-sm font-medium">{{ p.label }}</span>
                                <span class="mt-2 flex gap-1.5">
                                    <span v-for="c in p.swatches" :key="c" class="h-5 w-5 rounded-full border border-black/10" :style="{ backgroundColor: c }" />
                                </span>
                            </span>
                            <Check v-if="saved === p.value" class="h-4 w-4 text-primary" />
                        </button>
                    </div>
                </CardContent>
            </Card>
        </SettingsLayout>
    </TenantLayout>
</template>
