<script setup lang="ts">
import { Form, router } from '@inertiajs/vue3';
import { Grid3x3, Smartphone } from '@lucide/vue';
import { ref } from 'vue';
import PinController from '@/actions/App/Http/Controllers/Settings/PinController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useLocale } from '@/composables/useLocale';

export type TrustedDevice = {
    id: number;
    name: string;
    current: boolean;
    has_pin: boolean;
    valid: boolean;
    created_at: string | null;
    last_used_at: string | null;
};

export type PinSettings = {
    currentDeviceHasPin: boolean;
    canTrustThisDevice: boolean;
    devices: TrustedDevice[];
};

const props = defineProps<{ pin: PinSettings }>();

const { t, locale } = useLocale();
const editing = ref(false);

function formatDate(value: string | null): string {
    if (!value) {
        return t('never');
    }

    return new Intl.DateTimeFormat(locale.value === 'ru' ? 'ru-RU' : 'en-GB', {
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
    }).format(new Date(value));
}

function remove(device: TrustedDevice): void {
    const question = device.current
        ? t('Remove the PIN from this device?')
        : t('Remove :name from trusted devices?', { name: device.name });

    if (window.confirm(question)) {
        router.delete(PinController.destroy.url(device.id), {
            preserveScroll: true,
        });
    }
}

function removeAll(): void {
    if (window.confirm(t('Remove every trusted device and its PIN?'))) {
        router.delete(PinController.destroyAll.url(), { preserveScroll: true });
    }
}

const pinInputAttributes = {
    type: 'password',
    inputmode: 'numeric',
    pattern: '[0-9]{8}',
    maxlength: 8,
    minlength: 8,
    autocomplete: 'off',
    required: true,
} as const;
</script>

<template>
    <div class="space-y-6" data-test="manage-pin">
        <Heading
            variant="small"
            :title="t('PIN for quick sign-in')"
            :description="
                t(
                    'Unlock the admin on this device with an 8-digit PIN instead of your password. A new device always needs a full sign-in first.',
                )
            "
        />

        <div class="rounded-lg border border-border p-4">
            <div class="flex items-start gap-3">
                <div
                    class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-muted"
                >
                    <Grid3x3 class="size-5 text-muted-foreground" />
                </div>
                <div class="min-w-0 flex-1">
                    <p class="font-medium">{{ t('This device') }}</p>
                    <p class="mt-0.5 text-sm text-muted-foreground">
                        {{
                            props.pin.currentDeviceHasPin
                                ? t(
                                      'A PIN is set. You can sign in with it here.',
                                  )
                                : props.pin.canTrustThisDevice
                                  ? t('No PIN yet.')
                                  : t(
                                        'Sign in with your password to set a PIN on this device.',
                                    )
                        }}
                    </p>
                </div>
            </div>

            <Form
                v-if="
                    (props.pin.canTrustThisDevice ||
                        props.pin.currentDeviceHasPin) &&
                    (editing || !props.pin.currentDeviceHasPin)
                "
                v-bind="PinController.store.form()"
                :options="{ preserveScroll: true }"
                reset-on-success
                reset-on-error
                class="mt-4 grid gap-4 sm:grid-cols-2"
                v-slot="{ errors, processing }"
                @success="editing = false"
            >
                <div class="grid gap-2">
                    <Label for="pin">{{ t('New PIN (8 digits)') }}</Label>
                    <Input id="pin" name="pin" v-bind="pinInputAttributes" />
                    <InputError :message="errors.pin" />
                </div>
                <div class="grid gap-2">
                    <Label for="pin_confirmation">{{
                        t('Repeat the PIN')
                    }}</Label>
                    <Input
                        id="pin_confirmation"
                        name="pin_confirmation"
                        v-bind="pinInputAttributes"
                    />
                </div>
                <div class="flex flex-wrap gap-3 sm:col-span-2">
                    <Button :disabled="processing" data-test="save-pin">
                        {{ t('Save PIN') }}
                    </Button>
                    <Button
                        v-if="editing"
                        type="button"
                        variant="ghost"
                        @click="editing = false"
                    >
                        {{ t('Cancel') }}
                    </Button>
                </div>
            </Form>

            <div
                v-else-if="props.pin.currentDeviceHasPin"
                class="mt-4 flex flex-wrap gap-3"
            >
                <Button variant="outline" @click="editing = true">
                    {{ t('Change PIN') }}
                </Button>
            </div>
        </div>

        <div v-if="props.pin.devices.length" class="space-y-3">
            <p class="text-sm font-medium">{{ t('Trusted devices') }}</p>
            <ul class="divide-y divide-border rounded-lg border border-border">
                <li
                    v-for="device in props.pin.devices"
                    :key="device.id"
                    class="flex items-center gap-3 p-3"
                >
                    <Smartphone class="size-5 shrink-0 text-muted-foreground" />
                    <div class="min-w-0 flex-1">
                        <p class="flex flex-wrap items-center gap-2 text-sm">
                            <span class="font-medium">{{ device.name }}</span>
                            <Badge v-if="device.current" variant="secondary">
                                {{ t('This device') }}
                            </Badge>
                            <Badge
                                v-if="!device.has_pin || !device.valid"
                                variant="outline"
                            >
                                {{ t('PIN off') }}
                            </Badge>
                        </p>
                        <p class="text-xs text-muted-foreground">
                            {{
                                t('Added :date · last sign-in :last', {
                                    date: formatDate(device.created_at),
                                    last: formatDate(device.last_used_at),
                                })
                            }}
                        </p>
                    </div>
                    <Button
                        variant="ghost"
                        size="sm"
                        class="text-destructive"
                        :data-test="`remove-device-${device.id}`"
                        @click="remove(device)"
                    >
                        {{ t('Remove') }}
                    </Button>
                </li>
            </ul>
            <Button
                v-if="props.pin.devices.length > 1"
                variant="outline"
                size="sm"
                @click="removeAll"
            >
                {{ t('Remove all devices') }}
            </Button>
        </div>
    </div>
</template>
