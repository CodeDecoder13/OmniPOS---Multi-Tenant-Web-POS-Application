<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useBrand } from '@/composables/useBrand';
import AuthLayout from '@/layouts/AuthLayout.vue';

const brand = useBrand();

defineProps<{
    email: string;
}>();
</script>

<template>
    <AuthLayout
        title="Connect your SociaMart account"
        :description="`A ${brand.name} account already exists for ${email}. Enter its password to connect it to SociaMart.`"
    >
        <Head title="Connect SociaMart" />

        <Form
            method="post"
            action="/auth/sociamart/link"
            reset-on-success
            v-slot="{ errors, processing }"
        >
            <div class="space-y-6">
                <div class="grid gap-2">
                    <Label for="password">Password</Label>
                    <PasswordInput
                        id="password"
                        name="password"
                        class="mt-1 block w-full"
                        required
                        autocomplete="current-password"
                        autofocus
                    />
                    <InputError :message="errors.password" />
                </div>

                <Button
                    class="w-full"
                    :disabled="processing"
                    data-test="sociamart-link-button"
                >
                    <Spinner v-if="processing" />
                    Connect and sign in
                </Button>
            </div>
        </Form>
    </AuthLayout>
</template>
