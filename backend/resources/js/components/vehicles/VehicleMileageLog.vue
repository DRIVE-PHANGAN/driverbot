<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { Gauge, Pencil, Plus, Save, Trash2, X } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';
import { useLocale } from '@/composables/useLocale';
import { formatDate } from '@/lib/bookings';
import type { VehicleMaintenance, VehicleMileageReading } from '@/types';

const props = defineProps<{
    vehicleId: number;
    maintenance: VehicleMaintenance;
}>();

const { t } = useLocale();
const { canDeleteRecords } = useAdminCapabilities();
const editId = ref<number | null>(null);
const showAll = ref(false);

type MileageForm = { read_on: string; odometer_km: string; note: string };
const form = useForm<MileageForm>(empty());

function empty(): MileageForm {
    return { read_on: props.maintenance.today, odometer_km: '', note: '' };
}

const current = computed(() => props.maintenance.summary.mileage);
const visible = computed(() =>
    showAll.value
        ? props.maintenance.mileage_readings
        : props.maintenance.mileage_readings.slice(0, 5),
);

/** Readings come newest first; the change since the previous one shows how much the bike rode. */
function delta(index: number): number | null {
    const list = props.maintenance.mileage_readings;
    const next = list[index + 1];

    return next ? list[index].odometer_km - next.odometer_km : null;
}

function km(value: number): string {
    return `${value.toLocaleString()} ${t('km')}`;
}

function edit(reading: VehicleMileageReading): void {
    form.defaults({
        read_on: reading.read_on,
        odometer_km: String(reading.odometer_km),
        note: reading.note ?? '',
    });
    form.reset();
    form.clearErrors();
    editId.value = reading.id;
}

function cancel(): void {
    editId.value = null;
    form.defaults(empty());
    form.reset();
    form.clearErrors();
}

function submit(): void {
    const id = editId.value;
    form.transform((data) => ({
        ...data,
        odometer_km: data.odometer_km === '' ? null : Number(data.odometer_km),
    }))[id ? 'put' : 'post'](
        id
            ? `/vehicles/${props.vehicleId}/mileage/${id}`
            : `/vehicles/${props.vehicleId}/mileage`,
        { preserveScroll: true, onSuccess: () => cancel() },
    );
}

function remove(reading: VehicleMileageReading): void {
    if (!window.confirm(t('Delete this mileage reading?'))) {
        return;
    }

    router.delete(`/vehicles/${props.vehicleId}/mileage/${reading.id}`, {
        preserveScroll: true,
        onSuccess: () => {
            if (editId.value === reading.id) {
                cancel();
            }
        },
    });
}
</script>

<template>
    <div class="mt-8 min-w-0" data-vehicle-mileage>
        <div class="flex flex-wrap items-baseline justify-between gap-3">
            <h3 class="font-semibold">{{ t('Mileage') }}</h3>
            <p
                v-if="current"
                class="flex items-center gap-1.5 text-sm"
                data-vehicle-mileage-current
            >
                <Gauge class="size-4 text-muted-foreground" />
                <span class="font-semibold tabular-nums">{{
                    km(current.km)
                }}</span>
                <span class="text-muted-foreground"
                    >· {{ formatDate(current.on) }}</span
                >
            </p>
        </div>
        <p class="mt-1 text-xs text-muted-foreground">
            {{
                t(
                    'Readings from the odometer with their dates. Kilometres typed in the service log count too.',
                )
            }}
        </p>

        <form
            class="mt-3 flex flex-wrap items-start gap-2"
            data-vehicle-mileage-form
            @submit.prevent="submit"
        >
            <label class="grid gap-1 text-xs">
                <span class="text-muted-foreground">{{ t('Date') }}</span>
                <Input
                    v-model="form.read_on"
                    type="date"
                    required
                    class="w-40"
                />
                <InputError :message="form.errors.read_on" />
            </label>
            <label class="grid gap-1 text-xs">
                <span class="text-muted-foreground">{{
                    t('Odometer, km')
                }}</span>
                <Input
                    v-model="form.odometer_km"
                    type="number"
                    min="0"
                    inputmode="numeric"
                    required
                    class="w-36"
                />
                <InputError :message="form.errors.odometer_km" />
            </label>
            <label class="grid min-w-48 flex-1 gap-1 text-xs">
                <span class="text-muted-foreground">{{
                    t('Note (optional)')
                }}</span>
                <Input
                    v-model="form.note"
                    maxlength="255"
                    :placeholder="t('e.g. returned by customer')"
                />
                <InputError :message="form.errors.note" />
            </label>
            <div class="flex gap-2 self-end pb-px">
                <Button type="submit" :disabled="form.processing"
                    ><component :is="editId ? Save : Plus" />{{
                        editId ? t('Save') : t('Add')
                    }}</Button
                >
                <Button
                    v-if="editId"
                    type="button"
                    variant="ghost"
                    @click="cancel"
                    ><X />{{ t('Cancel') }}</Button
                >
            </div>
        </form>

        <ul
            v-if="maintenance.mileage_readings.length"
            class="mt-3 divide-y rounded-lg border"
        >
            <li
                v-for="(reading, index) in visible"
                :key="reading.id"
                class="flex items-center gap-3 px-3 py-2 text-sm"
                :class="{ 'bg-primary/5': editId === reading.id }"
                data-vehicle-mileage-reading
            >
                <span class="w-28 shrink-0 text-xs text-muted-foreground">{{
                    formatDate(reading.read_on)
                }}</span>
                <span class="w-28 shrink-0 font-medium tabular-nums">{{
                    km(reading.odometer_km)
                }}</span>
                <span
                    v-if="delta(index) !== null"
                    class="w-24 shrink-0 text-xs tabular-nums"
                    :class="
                        delta(index)! < 0
                            ? 'text-destructive'
                            : 'text-muted-foreground'
                    "
                    >{{ delta(index)! >= 0 ? '+' : ''
                    }}{{ km(delta(index)!) }}</span
                >
                <span v-else class="w-24 shrink-0"></span>
                <span
                    class="min-w-0 flex-1 truncate text-xs text-muted-foreground"
                    >{{ reading.note }}</span
                >
                <div class="flex shrink-0 gap-0.5">
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        class="size-7"
                        :title="t('Edit')"
                        @click="edit(reading)"
                        ><Pencil class="size-3.5"
                    /></Button>
                    <Button
                        v-if="canDeleteRecords"
                        type="button"
                        variant="ghost"
                        size="icon"
                        class="size-7"
                        :title="t('Delete')"
                        @click="remove(reading)"
                        ><Trash2 class="size-3.5"
                    /></Button>
                </div>
            </li>
        </ul>
        <button
            v-if="maintenance.mileage_readings.length > 5"
            type="button"
            class="mt-2 text-xs text-primary hover:underline"
            @click="showAll = !showAll"
        >
            {{
                showAll
                    ? t('Show less')
                    : t('Show all (:count)', {
                          count: maintenance.mileage_readings.length,
                      })
            }}
        </button>
    </div>
</template>
