<script setup lang="ts">
import { Check } from 'lucide-vue-next';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useBrand } from '@/composables/useBrand';
import type { Plan } from '@/types';

defineProps<{ plans: Plan[] }>();

const brand = useBrand();

// Limits come from the plans table, so the page can never disagree with what the app enforces.
const count = (n: number | null, unit: string) =>
    n === null ? `Unlimited ${unit}` : `${n.toLocaleString('en-PH')} ${unit}`;
const bullets = (p: Plan) => [
    count(p.max_branches, p.max_branches === 1 ? 'branch' : 'branches'),
    count(p.max_users, p.max_users === 1 ? 'user' : 'users'),
    count(p.max_products, p.max_products === 1 ? 'product' : 'products'),
    ...(['medium', 'enterprise'].includes(p.slug) ? ['AI Insights'] : []),
    ...(p.slug === 'enterprise' ? ['Receipt design'] : []),
];
</script>

<template>
    <div
        class="mx-auto grid max-w-6xl gap-6 px-4 sm:grid-cols-2 sm:px-6 lg:grid-cols-4 lg:px-8"
    >
        <Card
            v-for="plan in plans"
            :key="plan.slug"
            class="relative"
            :class="plan.slug === 'medium' ? 'ring-2 ring-brand-600' : ''"
        >
            <CardHeader>
                <CardTitle class="text-xl">{{ plan.name }}</CardTitle>
                <p class="text-sm text-muted-foreground">
                    Billed on {{ brand.company }}
                </p>
            </CardHeader>
            <CardContent class="flex flex-1 flex-col">
                <ul class="flex-1 space-y-3">
                    <li
                        v-for="b in bullets(plan)"
                        :key="b"
                        class="flex items-start gap-3 text-sm"
                    >
                        <Check
                            class="mt-0.5 h-4 w-4 shrink-0 text-brand-600"
                        />{{ b }}
                    </li>
                </ul>
                <a
                    :href="brand.signInUrl"
                    class="mt-8 block rounded-lg py-3 text-center text-sm font-semibold transition"
                    :class="
                        plan.slug === 'medium'
                            ? 'bg-brand-600 text-white shadow-md hover:bg-brand-700'
                            : 'border border-border text-foreground hover:bg-accent'
                    "
                >
                    Subscribe on {{ brand.company }}
                </a>
            </CardContent>
        </Card>
    </div>
</template>
