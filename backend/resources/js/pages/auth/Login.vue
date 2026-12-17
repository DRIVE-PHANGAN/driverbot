<script setup lang="ts">
import { Form, Head, usePage } from '@inertiajs/vue3';
import { Grid3x3 } from '@lucide/vue';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import PinUnlock from '@/components/PinUnlock.vue';
import { useLocale } from '@/composables/useLocale';
import { store } from '@/routes/login';
import { request } from '@/routes/password';
/* @chisel-passkeys */
import PasskeyVerify from '@/components/PasskeyVerify.vue';
/* @end-chisel-passkeys */

defineOptions({
    layout: {
        title: 'Log in to your account',
        description: 'Enter your email and password below to log in',
    },
});

const props = defineProps<{
    status?: string;
    canResetPassword: boolean;
    pinSignIn?: { name: string; locked: boolean } | null;
}>();

const { t } = useLocale();
const page = usePage<{ errors: Record<string, string> }>();
const usePin = ref(Boolean(props.pinSignIn && !props.pinSignIn.locked));
</script>

<template>
    <Head title="Log in" />

    <PinUnlock
        v-if="pinSignIn && usePin"
        :name="pinSignIn.name"
        :locked="pinSignIn.locked"
        :error="page.props.errors.pin"
        @use-password="usePin = false"
    />

    <div
        v-if="pinSignIn?.locked"
        class="mb-4 rounded-md border border-amber-300 bg-amber-50 p-3 text-center text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100"
    >
        {{
            t(
                'The PIN was turned off after too many wrong attempts. Sign in with your password.',
            )
        }}
    </div>

    <Button
        v-if="pinSignIn && !pinSignIn.locked"
        type="button"
        variant="outline"
        class="mb-3 w-full"
        data-test="use-pin"
        @click="usePin = true"
    >
        <Grid3x3 class="h-4 w-4" />
        {{ t('Sign in with PIN') }}
    </Button>

    <div
        v-if="status"
        class="mb-4 text-center text-sm font-medium text-green-600"
    >
        {{ status }}
    </div>

    <!-- @chisel-passkeys -->
    <PasskeyVerify />
    <!-- @end-chisel-passkeys -->

    <Form
        v-bind="store.form()"
        :reset-on-success="['password']"
        v-slot="{ errors, processing }"
        class="flex flex-col gap-6"
    >
        <div class="grid gap-6">
            <div class="grid gap-2">
                <Label for="email">Email address</Label>
                <Input
                    id="email"
                    type="email"
                    name="email"
                    required
                    autofocus
                    :tabindex="1"
                    autocomplete="email"
                    placeholder="email@example.com"
                />
                <InputError :message="errors.email" />
            </div>

            <div class="grid gap-2">
                <div
                    class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1"
                >
                    <Label for="password">Password</Label>
                    <TextLink
                        v-if="canResetPassword"
                        :href="request()"
                        class="text-sm whitespace-nowrap"
                        :tabindex="5"
                    >
                        Forgot your password?
                    </TextLink>
                </div>
                <PasswordInput
                    id="password"
                    name="password"
                    required
                    :tabindex="2"
                    autocomplete="current-password"
                    placeholder="Password"
                />
                <InputError :message="errors.password" />
            </div>

            <div class="flex items-center justify-between">
                <Label for="remember" class="flex items-center space-x-3">
                    <Checkbox id="remember" name="remember" :tabindex="3" />
                    <span>Remember me</span>
                </Label>
            </div>

            <Button
                type="submit"
                class="mt-4 w-full"
                :tabindex="4"
                :disabled="processing"
                data-test="login-button"
            >
                <Spinner v-if="processing" />
                Log in
            </Button>
        </div>
    </Form>
</template>
