<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ChevronDown, ShieldCheck, Wallet, Layers, RefreshCw } from 'lucide-vue-next';
import { ref } from 'vue';
import PlanCards from '@/components/PlanCards.vue';
import { Card } from '@/components/ui/card';
import { useBrand } from '@/composables/useBrand';
import PublicLayout from '@/layouts/PublicLayout.vue';
import type { Plan } from '@/types';

defineProps<{ plans: Plan[] }>();

const brand = useBrand();

const value = [
    { icon: Layers, title: 'Replaces three tools', body: 'POS, inventory, and reporting in one place instead of three that don’t sync.' },
    { icon: Wallet, title: 'Billed on SociaMart', body: 'You subscribe and manage your plan on SociaMart. The POS never charges you separately.' },
    { icon: RefreshCw, title: 'Online and in-store in step', body: 'Online orders lower your stock once, and your in-store sales update what shoppers see online.' },
    { icon: ShieldCheck, title: 'Keep your data', body: 'Change plans any time. Your products, customers, and history stay put.' },
];

const faqs = [
    { q: 'Where do I subscribe?', a: 'On SociaMart. Choose Subscribe on any plan and sign in with your SociaMart account; your POS plan follows the plan you hold there.' },
    { q: 'Can I switch plans later?', a: 'Yes. Change your plan on SociaMart and the POS limits update the next time your account syncs.' },
    { q: 'What happens at the limit?', a: 'The POS stops you from adding more branches, users, or products than your plan allows, and tells you which plan to move to.' },
    { q: 'Which payment methods can my customers use?', a: 'Cash, card, GCash, Maya, bank transfer, and split payments, on every plan.' },
];

const open = ref<number | null>(null);
</script>

<template>
    <Head title="Pricing">
        <meta name="description" :content="`${brand.name} plans for SociaMart sellers: Micro, Small, Medium and Enterprise. Branch, user and product limits for each plan.`" />
        <link rel="canonical" :href="`${brand.url}/pricing`" />
    </Head>

    <PublicLayout>
        <section class="relative overflow-hidden">
            <div class="hero-bg absolute inset-0"></div>
            <div class="relative mx-auto max-w-4xl px-4 pb-10 pt-20 text-center sm:px-6 sm:pt-24 lg:px-8" data-animate>
                <h1 class="text-4xl font-extrabold tracking-tight sm:text-5xl">
                    Plans that
                    <span class="bg-gradient-to-r from-brand-600 to-brand-alt-600 bg-clip-text text-transparent dark:from-brand-400 dark:to-brand-alt-400">grow with you</span>
                </h1>
                <p class="mx-auto mt-5 max-w-2xl text-lg text-gray-600 dark:text-gray-400">
                    Four plans, billed on {{ brand.company }}. Pick the one that fits the number of branches, staff, and products you run.
                </p>
            </div>
        </section>

        <section class="pb-16 pt-6" data-animate>
            <PlanCards :plans="plans" />
        </section>

        <section class="py-16 sm:py-20">
            <div class="mx-auto max-w-6xl px-4 sm:px-6 lg:px-8">
                <h2 class="text-center text-3xl font-bold" data-animate>Why sellers use {{ brand.name }}</h2>
                <div class="mt-10 grid gap-6 sm:grid-cols-2 lg:grid-cols-4" data-animate>
                    <Card v-for="v in value" :key="v.title" class="gap-2 p-6">
                        <component :is="v.icon" class="h-6 w-6 text-brand-600" />
                        <h3 class="mt-1 font-semibold">{{ v.title }}</h3>
                        <p class="text-sm text-muted-foreground">{{ v.body }}</p>
                    </Card>
                </div>
            </div>
        </section>

        <section class="border-t border-gray-200 bg-gray-50/50 py-16 dark:border-gray-800 dark:bg-gray-900/30">
            <div class="mx-auto max-w-3xl px-4 sm:px-6">
                <h2 class="text-center text-3xl font-bold" data-animate>Pricing questions</h2>
                <div class="mt-10 space-y-3" data-animate>
                    <Card v-for="(f, i) in faqs" :key="f.q" class="gap-0 py-0">
                        <button class="flex w-full items-center justify-between px-6 py-4 text-left" :aria-expanded="open === i" @click="open = open === i ? null : i">
                            <span class="text-sm font-semibold">{{ f.q }}</span>
                            <ChevronDown class="h-5 w-5 shrink-0 text-muted-foreground transition-transform" :class="open === i ? 'rotate-180' : ''" />
                        </button>
                        <p v-show="open === i" class="border-t px-6 py-4 text-sm text-muted-foreground">{{ f.a }}</p>
                    </Card>
                </div>
            </div>
        </section>

        <section class="py-16 sm:py-20">
            <div class="mx-auto max-w-3xl px-4 text-center" data-animate>
                <h2 class="text-3xl font-bold">Ready to start selling?</h2>
                <p class="mt-3 text-gray-600 dark:text-gray-400">Sign in with your {{ brand.company }} account and your store is set up for you.</p>
                <div class="mt-8 flex flex-wrap justify-center gap-3">
                    <a :href="brand.signInUrl" class="rounded-lg bg-brand-600 px-6 py-3 text-sm font-semibold text-white shadow-md transition hover:bg-brand-700">Get started</a>
                    <Link href="/features" class="rounded-lg border border-gray-300 px-6 py-3 text-sm font-semibold text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-gray-800">Explore Features</Link>
                </div>
            </div>
        </section>
    </PublicLayout>
</template>
