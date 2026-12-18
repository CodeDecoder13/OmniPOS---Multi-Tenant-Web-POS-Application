<script setup lang="ts">
defineProps<{
    label?: string;
}>();
</script>

<template>
    <a
        href="/auth/sociamart/redirect"
        class="inline-flex w-full items-center justify-center gap-3 rounded-md border border-input bg-background px-4 py-2.5 text-sm font-medium text-foreground shadow-sm transition-colors hover:bg-accent hover:text-accent-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
        data-test="sociamart-signin"
    >
        {{ label ?? 'Sign in with SociaMart' }}
    </a>
</template>
