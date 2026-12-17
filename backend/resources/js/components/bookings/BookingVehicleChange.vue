<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { AlertTriangle, Bike, RefreshCw, Save } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useLocale } from '@/composables/useLocale';
import { adminRequest } from '@/lib/adminRequest';
import { formatDate, formatMoney } from '@/lib/bookings';
import type { BookingDetail } from '@/types';

type VehicleOption = {
    id: number;
    name: string;
    type: string;
    inventory_code: string | null;
    icon_url: string | null;
    quote: { final_total: number; currency: string; total_days: number } | null;
};

const props = withDefaults(
    defineProps<{
        booking: BookingDetail;
        submitUrl: string;
        /** change: swap the vehicle in this booking; reoffer: a closed request gets a new request with another vehicle. */
        mode?: 'change' | 'reoffer';
    }>(),
    { mode: 'change' },
);
const reoffer = computed(() => props.mode === 'reoffer');
const { t } = useLocale();

const open = ref(false);
const loading = ref(false);
const loadError = ref('');
const options = ref<VehicleOption[]>([]);
const form = useForm<{ vehicle_id: number | null; price_mode: 'keep' | 'new' }>(
    { vehicle_id: null, price_mode: 'keep' },
);

const currentPrice = computed(() => props.booking.price_snapshots[0] ?? null);
const selected = computed(
    () => options.value.find((item) => item.id === form.vehicle_id) ?? null,
);
const priceDifference = computed(() =>
    selected.value?.quote && currentPrice.value
        ? selected.value.quote.final_total - currentPrice.value.final_total
        : null,
);
const canSave = computed(
    () =>
        selected.value !== null &&
        !form.processing &&
        (form.price_mode === 'keep' || selected.value.quote !== null),
);

const errorMessage = computed(() => {
    const message =
        (form.errors as Record<string, string | undefined>).vehicle ||
        form.errors.vehicle_id ||
        form.errors.price_mode;

    return message ? t(message) : undefined;
});

watch(open, (value) => {
    if (value) {
        form.reset();
        form.clearErrors();
        void loadOptions();
    }
});

watch(selected, (vehicle) => {
    if (vehicle && !vehicle.quote) {
        form.price_mode = 'keep';
    }
});

async function loadOptions(): Promise<void> {
    loading.value = true;
    loadError.value = '';
    options.value = [];

    try {
        const { data } = await adminRequest<VehicleOption[]>(
            `/bookings/${props.booking.public_id}/vehicle-options`,
        );
        options.value = data;
    } catch {
        loadError.value = t('The list of free vehicles could not be loaded.');
    } finally {
        loading.value = false;
    }
}

function save(): void {
    const options = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };

    if (reoffer.value) {
        form.post(props.submitUrl, options);
    } else {
        form.patch(props.submitUrl, options);
    }
}

function signedMoney(value: number, currency: string): string {
    return `${value > 0 ? '+' : value < 0 ? '−' : ''}${formatMoney(Math.abs(value), currency)}`;
}
</script>

<template>
    <Button v-if="reoffer" data-reoffer-action @click="open = true">
        <Bike />{{ t('Offer another vehicle') }}
    </Button>
    <Button
        v-else
        variant="outline"
        data-change-vehicle-action
        @click="open = true"
    >
        <Bike />{{ t('Vehicle') }}
    </Button>

    <Dialog v-model:open="open">
        <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
            <DialogHeader>
                <DialogTitle>{{
                    reoffer ? t('Offer another vehicle') : t('Change vehicle')
                }}</DialogTitle>
                <DialogDescription>
                    {{
                        reoffer
                            ? t(
                                  'A new request is created for the same client, dates and delivery with the chosen vehicle. This closed request stays in history. Then send the client a link to confirm the new request.',
                              )
                            : t(
                                  'Only vehicles free for the same dates are shown. Dates stay unchanged.',
                              )
                    }}
                </DialogDescription>
            </DialogHeader>

            <form class="space-y-5" @submit.prevent="save">
                <div class="rounded-md border bg-muted/30 p-3 text-sm">
                    <p class="text-muted-foreground">
                        {{
                            reoffer
                                ? t('Vehicle in the closed request')
                                : t('Current vehicle')
                        }}
                    </p>
                    <p class="font-medium">
                        {{ booking.vehicle.name
                        }}<span
                            v-if="booking.vehicle.inventory_code"
                            class="text-muted-foreground"
                        >
                            · {{ booking.vehicle.inventory_code }}</span
                        >
                    </p>
                    <p class="mt-1 text-muted-foreground">
                        {{ formatDate(booking.starts_on) }} —
                        {{ formatDate(booking.ends_on) }}
                        <template v-if="currentPrice">
                            ·
                            {{
                                formatMoney(
                                    currentPrice.final_total,
                                    currentPrice.currency,
                                )
                            }}
                        </template>
                    </p>
                </div>

                <p v-if="loading" class="text-sm text-muted-foreground">
                    {{ t('Looking for free vehicles…') }}
                </p>
                <div
                    v-else-if="loadError"
                    class="flex items-center justify-between gap-3 rounded-md border border-destructive/30 p-3 text-sm text-destructive"
                >
                    <span class="flex gap-2">
                        <AlertTriangle class="size-4 shrink-0" />{{ loadError }}
                    </span>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        @click="loadOptions"
                    >
                        <RefreshCw />{{ t('Retry') }}
                    </Button>
                </div>
                <p
                    v-else-if="options.length === 0"
                    class="rounded-md border p-3 text-sm text-muted-foreground"
                >
                    {{ t('No other vehicle is free for these dates.') }}
                </p>
                <fieldset v-else class="space-y-2">
                    <legend class="mb-2 text-sm font-medium">
                        {{ t('Free vehicles') }}
                    </legend>
                    <label
                        v-for="vehicle in options"
                        :key="vehicle.id"
                        class="flex cursor-pointer items-center gap-3 rounded-md border p-3 text-sm transition-colors hover:bg-muted/40"
                        :class="
                            form.vehicle_id === vehicle.id
                                ? 'border-primary bg-primary/5'
                                : ''
                        "
                        data-vehicle-option
                    >
                        <input
                            v-model="form.vehicle_id"
                            type="radio"
                            name="vehicle_id"
                            :value="vehicle.id"
                            class="size-4"
                        />
                        <img
                            v-if="vehicle.icon_url"
                            :src="vehicle.icon_url"
                            alt=""
                            class="size-8 shrink-0 object-contain"
                        />
                        <span class="min-w-0 flex-1">
                            <span class="block truncate font-medium">{{
                                vehicle.name
                            }}</span>
                            <span
                                v-if="vehicle.inventory_code"
                                class="block text-xs text-muted-foreground"
                                >{{ vehicle.inventory_code }}</span
                            >
                        </span>
                        <span class="text-right tabular-nums">
                            <template v-if="vehicle.quote">{{
                                formatMoney(
                                    vehicle.quote.final_total,
                                    vehicle.quote.currency,
                                )
                            }}</template>
                            <span v-else class="text-xs text-muted-foreground">
                                {{ t('No price for these dates') }}
                            </span>
                        </span>
                    </label>
                </fieldset>

                <fieldset v-if="selected" class="space-y-2">
                    <legend class="mb-2 text-sm font-medium">
                        {{
                            reoffer
                                ? t('Price in the new request')
                                : t('Price after the change')
                        }}
                    </legend>
                    <label
                        class="flex cursor-pointer items-start gap-3 rounded-md border p-3 text-sm"
                        :class="
                            form.price_mode === 'keep'
                                ? 'border-primary bg-primary/5'
                                : ''
                        "
                    >
                        <input
                            v-model="form.price_mode"
                            type="radio"
                            name="price_mode"
                            value="keep"
                            class="mt-0.5 size-4"
                        />
                        <span class="flex-1">
                            <span class="block font-medium">{{
                                t('Keep the current price')
                            }}</span>
                            <span class="block text-muted-foreground">{{
                                t(
                                    'The client pays the same amount as agreed before.',
                                )
                            }}</span>
                        </span>
                        <strong v-if="currentPrice" class="tabular-nums">{{
                            formatMoney(
                                currentPrice.final_total,
                                currentPrice.currency,
                            )
                        }}</strong>
                    </label>
                    <label
                        class="flex items-start gap-3 rounded-md border p-3 text-sm"
                        :class="[
                            form.price_mode === 'new'
                                ? 'border-primary bg-primary/5'
                                : '',
                            selected.quote
                                ? 'cursor-pointer'
                                : 'cursor-not-allowed opacity-60',
                        ]"
                    >
                        <input
                            v-model="form.price_mode"
                            type="radio"
                            name="price_mode"
                            value="new"
                            class="mt-0.5 size-4"
                            :disabled="!selected.quote"
                        />
                        <span class="flex-1">
                            <span class="block font-medium">{{
                                t('Use the new vehicle price')
                            }}</span>
                            <span class="block text-muted-foreground">{{
                                selected.quote
                                    ? t(
                                          'A new automatic price is calculated for the new vehicle and the same dates.',
                                      )
                                    : t('No price for these dates')
                            }}</span>
                        </span>
                        <span
                            v-if="selected.quote"
                            class="text-right tabular-nums"
                        >
                            <strong class="block">{{
                                formatMoney(
                                    selected.quote.final_total,
                                    selected.quote.currency,
                                )
                            }}</strong>
                            <span
                                v-if="
                                    priceDifference !== null &&
                                    priceDifference !== 0
                                "
                                class="block text-xs text-muted-foreground"
                                >{{
                                    signedMoney(
                                        priceDifference,
                                        selected.quote.currency,
                                    )
                                }}</span
                            >
                        </span>
                    </label>
                </fieldset>

                <InputError :message="errorMessage" />

                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        @click="open = false"
                        >{{ t('Close') }}</Button
                    >
                    <Button
                        type="submit"
                        :disabled="!canSave"
                        data-save-vehicle-change
                        ><Save />{{
                            reoffer
                                ? t('Create new request')
                                : t('Change vehicle')
                        }}</Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
