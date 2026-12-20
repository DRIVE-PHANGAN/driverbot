<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { AlertTriangle, ArrowRightLeft, RefreshCw } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import AdminDateInput from '@/components/AdminDateInput.vue';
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
import { Input } from '@/components/ui/input';
import { useLocale } from '@/composables/useLocale';
import { adminRequest } from '@/lib/adminRequest';
import { formatDate, formatMoney } from '@/lib/bookings';
import type { BookingDetail } from '@/types';

type VehicleOption = {
    id: number;
    name: string;
    inventory_code: string | null;
    icon_url: string | null;
    quote: { final_total: number; currency: string; total_days: number } | null;
};

const props = defineProps<{ booking: BookingDetail; submitUrl: string }>();
const { t } = useLocale();

const open = ref(false);
const loading = ref(false);
const loadError = ref('');
const options = ref<VehicleOption[]>([]);
const form = useForm<{
    vehicle_id: number | null;
    swap_on: string;
    swap_time: string;
}>({ vehicle_id: null, swap_on: '', swap_time: '12:00' });

function shiftDay(date: string, days: number): string {
    const value = new Date(`${date}T00:00:00Z`);
    value.setUTCDate(value.getUTCDate() + days);

    return value.toISOString().slice(0, 10);
}

const firstSwapDay = computed(() => shiftDay(props.booking.starts_on, 1));
const lastSwapDay = computed(() => shiftDay(props.booking.ends_on, -1));
const validDay = computed(
    () =>
        form.swap_on !== '' &&
        form.swap_on >= firstSwapDay.value &&
        form.swap_on <= lastSwapDay.value,
);
const validTime = computed(() => /^\d{2}:\d{2}$/.test(form.swap_time));

// The agreed total is split by days, the same way the server does it.
const split = computed(() => {
    const price = props.booking.price_snapshots[0];

    if (!price || !validDay.value) {
        return null;
    }

    const day = 86_400_000;
    const start = Date.parse(`${props.booking.starts_on}T00:00:00Z`);
    const swap = Date.parse(`${form.swap_on}T00:00:00Z`);
    const end = Date.parse(`${props.booking.ends_on}T00:00:00Z`);
    const firstDays = Math.round((swap - start) / day);
    const secondDays = Math.round((end - swap) / day);
    const first = Math.round(
        (price.final_total * firstDays) / Math.max(1, firstDays + secondDays),
    );

    return {
        firstDays,
        secondDays,
        first,
        second: price.final_total - first,
        currency: price.currency,
    };
});

const errorMessage = computed(() => {
    const errors = form.errors as Record<string, string | undefined>;
    const message =
        errors.vehicle ||
        errors.vehicle_id ||
        errors.swap_on ||
        errors.swap_time;

    return message ? t(message) : undefined;
});

watch(open, (value) => {
    if (value) {
        form.reset();
        form.clearErrors();
        form.swap_time = props.booking.pickup_time?.slice(0, 5) || '12:00';
        options.value = [];
        loadError.value = '';
    }
});

watch(
    () => [form.swap_on, form.swap_time],
    () => {
        form.vehicle_id = null;

        if (validDay.value && validTime.value) {
            void loadOptions();
        } else {
            options.value = [];
        }
    },
);

async function loadOptions(): Promise<void> {
    loading.value = true;
    loadError.value = '';
    const query = new URLSearchParams({
        swap_on: form.swap_on,
        swap_time: form.swap_time,
    });

    try {
        const { data } = await adminRequest<VehicleOption[]>(
            `/bookings/${props.booking.public_id}/swap-options?${query.toString()}`,
        );
        options.value = data;
    } catch {
        loadError.value = t('The list of free vehicles could not be loaded.');
    } finally {
        loading.value = false;
    }
}

function save(): void {
    form.post(props.submitUrl, {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    });
}
</script>

<template>
    <Button variant="outline" data-swap-vehicle-action @click="open = true">
        <ArrowRightLeft />{{ t('Swap bike from a date') }}
    </Button>

    <Dialog v-model:open="open">
        <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
            <DialogHeader>
                <DialogTitle>{{ t('Swap bike from a date') }}</DialogTitle>
                <DialogDescription>
                    {{
                        t(
                            'Until the swap the customer rides the current bike, after it the new one. The return date stays the same; each part becomes its own booking linked to this one.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>

            <form class="space-y-5" @submit.prevent="save">
                <p class="text-sm text-muted-foreground">
                    {{ booking.vehicle.name }}:
                    {{ formatDate(booking.starts_on) }} —
                    {{ formatDate(booking.ends_on) }}
                </p>
                <div class="grid gap-4 sm:grid-cols-2">
                    <label class="min-w-0 text-sm" for="swap-on"
                        >{{ t('Swap date')
                        }}<AdminDateInput
                            id="swap-on"
                            v-model="form.swap_on"
                            :min="firstSwapDay"
                            :max="lastSwapDay"
                            class="mt-2"
                    /></label>
                    <label class="min-w-0 text-sm" for="swap-time"
                        >{{ t('Swap time')
                        }}<Input
                            id="swap-time"
                            v-model="form.swap_time"
                            type="time"
                            class="mt-2"
                    /></label>
                </div>

                <p
                    v-if="split"
                    class="rounded-md border bg-muted/30 p-3 text-sm"
                    data-swap-split
                >
                    {{ t('The agreed total is split by days') }}:
                    {{ booking.vehicle.name }} — {{ split.firstDays }}
                    {{ t('days') }},
                    <strong class="tabular-nums">{{
                        formatMoney(split.first, split.currency)
                    }}</strong
                    >; {{ t('new bike') }} — {{ split.secondDays }}
                    {{ t('days') }},
                    <strong class="tabular-nums">{{
                        formatMoney(split.second, split.currency)
                    }}</strong
                    >. {{ t('Each part can be changed later.') }}
                </p>

                <p
                    v-if="!validDay"
                    class="text-sm text-muted-foreground"
                    data-swap-pick-date
                >
                    {{ t('Choose the swap date to see free bikes.') }}
                </p>
                <p v-else-if="loading" class="text-sm text-muted-foreground">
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
                    data-swap-empty
                >
                    {{
                        t('No other bike is free from this date to the return.')
                    }}
                </p>
                <fieldset v-else class="space-y-2">
                    <legend class="mb-2 text-sm font-medium">
                        {{ t('Free bikes from the swap to the return') }}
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
                        data-swap-option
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
                        :disabled="form.vehicle_id === null || form.processing"
                        data-save-swap
                        ><ArrowRightLeft />{{ t('Swap bike') }}</Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
