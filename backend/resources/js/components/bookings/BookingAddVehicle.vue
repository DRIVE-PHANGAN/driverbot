<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { AlertTriangle, Plus, RefreshCw } from '@lucide/vue';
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
const form = useForm<{ vehicle_id: number | null }>({ vehicle_id: null });

// Bikes already in the booking are not offered again.
const takenVehicleIds = computed(() => {
    const ids = new Set<number>([props.booking.vehicle.id]);

    for (const member of props.booking.group?.bookings ?? []) {
        if (!member.removed) {
            ids.add(member.vehicle_id);
        }
    }

    return ids;
});
const available = computed(() =>
    options.value.filter((vehicle) => !takenVehicleIds.value.has(vehicle.id)),
);
const errorMessage = computed(() => {
    const message =
        (form.errors as Record<string, string | undefined>).vehicle ||
        form.errors.vehicle_id;

    return message ? t(message) : undefined;
});

watch(open, (value) => {
    if (value) {
        form.reset();
        form.clearErrors();
        void loadOptions();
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
    form.post(props.submitUrl, {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    });
}
</script>

<template>
    <Button variant="outline" data-add-vehicle-action @click="open = true">
        <Plus />{{ t('Add bike') }}
    </Button>

    <Dialog v-model:open="open">
        <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
            <DialogHeader>
                <DialogTitle>{{ t('Add a bike to this booking') }}</DialogTitle>
                <DialogDescription>
                    {{
                        t(
                            'The same customer, dates and delivery. Each bike gets its own price; the customer confirms all bikes with one link.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>

            <form class="space-y-5" @submit.prevent="save">
                <p class="text-sm text-muted-foreground">
                    {{ formatDate(booking.starts_on) }} —
                    {{ formatDate(booking.ends_on) }}
                </p>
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
                    v-else-if="available.length === 0"
                    class="rounded-md border p-3 text-sm text-muted-foreground"
                    data-add-vehicle-empty
                >
                    {{ t('No other vehicle is free for these dates.') }}
                </p>
                <fieldset v-else class="space-y-2">
                    <legend class="mb-2 text-sm font-medium">
                        {{ t('Free vehicles') }}
                    </legend>
                    <label
                        v-for="vehicle in available"
                        :key="vehicle.id"
                        class="flex cursor-pointer items-center gap-3 rounded-md border p-3 text-sm transition-colors hover:bg-muted/40"
                        :class="
                            form.vehicle_id === vehicle.id
                                ? 'border-primary bg-primary/5'
                                : ''
                        "
                        data-add-vehicle-option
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
                        data-save-add-vehicle
                        ><Plus />{{ t('Add bike') }}</Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
