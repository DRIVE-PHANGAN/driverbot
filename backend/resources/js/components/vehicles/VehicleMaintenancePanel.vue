<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { Pencil, Plus, Save, Trash2, X } from '@lucide/vue';
import { computed, ref } from 'vue';
import AdminSelect from '@/components/AdminSelect.vue';
import InputError from '@/components/InputError.vue';
import VehicleCoverageBadge from '@/components/vehicles/VehicleCoverageBadge.vue';
import VehicleMileageLog from '@/components/vehicles/VehicleMileageLog.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';
import { useLocale } from '@/composables/useLocale';
import { formatDate, formatMoney } from '@/lib/bookings';
import {
    maintenanceItemLabels,
    selectableMaintenanceItems,
} from '@/lib/vehicleMaintenance';
import type {
    VehicleCoverage,
    VehicleCoverageKind,
    VehicleMaintenance,
    VehicleMaintenanceItem,
    VehicleMaintenanceRecord,
} from '@/types';

const props = withDefaults(
    defineProps<{
        vehicleId: number;
        maintenance: VehicleMaintenance;
        /** Plates, green book numbers, insurance and tax; operators only read them. */
        documentsEditable?: boolean;
    }>(),
    { documentsEditable: true },
);

const { t } = useLocale();
const { canDeleteRecords } = useAdminCapabilities();

const registrationFields = [
    { key: 'plate_number', label: 'Number plate (Latin)', mono: false },
    { key: 'plate_number_th', label: 'Original plate (Thai)', mono: false },
    { key: 'chassis_number', label: 'Chassis number', mono: true },
    { key: 'engine_number', label: 'Engine number', mono: true },
] as const;

const kindLabels: Record<VehicleCoverageKind, string> = {
    insurance: 'Insurance',
    compulsory: 'Compulsory insurance',
    tax: 'Road tax',
};
const itemOptions = computed(() =>
    selectableMaintenanceItems.map((value) => ({
        value,
        label: t(maintenanceItemLabels[value]),
    })),
);
const kindOptions = computed(() =>
    (Object.keys(kindLabels) as VehicleCoverageKind[]).map((value) => ({
        value,
        label: t(kindLabels[value]),
    })),
);

/* Registration: plates and the numbers from the green book */
const plate = useForm({
    plate_number: props.maintenance.plate_number ?? '',
    plate_number_th: props.maintenance.plate_number_th ?? '',
    chassis_number: props.maintenance.chassis_number ?? '',
    engine_number: props.maintenance.engine_number ?? '',
});

function savePlate(): void {
    plate.put(`/vehicles/${props.vehicleId}/plate`, {
        preserveScroll: true,
        onSuccess: () => plate.defaults(),
    });
}

/* Service log */
type RecordForm = {
    entry_on: string;
    item: VehicleMaintenanceItem | '';
    amount_thb: string;
    odometer_km: string;
    note: string;
};
const record = useForm<RecordForm>(emptyRecord());
const recordEditId = ref<number | null>(null);

function emptyRecord(): RecordForm {
    return {
        entry_on: props.maintenance.today,
        item: 'oil',
        amount_thb: '',
        odometer_km: '',
        note: '',
    };
}

function editRecord(item: VehicleMaintenanceRecord): void {
    record.defaults({
        entry_on: item.entry_on,
        item: item.item === 'tires' ? '' : item.item,
        amount_thb: String(item.amount_thb),
        odometer_km: item.odometer_km === null ? '' : String(item.odometer_km),
        note: item.note ?? '',
    });
    record.reset();
    record.clearErrors();
    recordEditId.value = item.id;
}

function cancelRecord(): void {
    recordEditId.value = null;
    record.defaults(emptyRecord());
    record.reset();
    record.clearErrors();
}

function submitRecord(): void {
    const id = recordEditId.value;
    const url = id
        ? `/vehicles/${props.vehicleId}/maintenance/${id}`
        : `/vehicles/${props.vehicleId}/maintenance`;
    record
        .transform((data) => ({
            ...data,
            amount_thb: data.amount_thb === '' ? 0 : Number(data.amount_thb),
            odometer_km:
                data.odometer_km === '' ? null : Number(data.odometer_km),
        }))
        [id ? 'put' : 'post'](url, {
            preserveScroll: true,
            onSuccess: () => cancelRecord(),
        });
}

function removeRecord(item: VehicleMaintenanceRecord): void {
    if (!window.confirm(t('Delete this service record?'))) {
        return;
    }

    router.delete(`/vehicles/${props.vehicleId}/maintenance/${item.id}`, {
        preserveScroll: true,
        onSuccess: () => {
            if (recordEditId.value === item.id) {
                cancelRecord();
            }
        },
    });
}

/* Insurance and taxes */
type CoverageForm = {
    kind: VehicleCoverageKind;
    provider: string;
    policy_number: string;
    starts_on: string;
    valid_until: string;
    cost_thb: string;
    note: string;
};
const coverage = useForm<CoverageForm>(emptyCoverage());
const coverageEditId = ref<number | null>(null);

function emptyCoverage(): CoverageForm {
    return {
        kind: 'insurance',
        provider: '',
        policy_number: '',
        starts_on: props.maintenance.today,
        valid_until: '',
        cost_thb: '',
        note: '',
    };
}

function editCoverage(item: VehicleCoverage): void {
    coverage.defaults({
        kind: item.kind,
        provider: item.provider ?? '',
        policy_number: item.policy_number ?? '',
        starts_on: item.starts_on ?? '',
        valid_until: item.valid_until,
        cost_thb: item.cost_thb ? String(item.cost_thb) : '',
        note: item.note ?? '',
    });
    coverage.reset();
    coverage.clearErrors();
    coverageEditId.value = item.id;
}

function cancelCoverage(): void {
    coverageEditId.value = null;
    coverage.defaults(emptyCoverage());
    coverage.reset();
    coverage.clearErrors();
}

function submitCoverage(): void {
    const id = coverageEditId.value;
    const url = id
        ? `/vehicles/${props.vehicleId}/coverages/${id}`
        : `/vehicles/${props.vehicleId}/coverages`;
    coverage
        .transform((data) => ({
            ...data,
            starts_on: data.starts_on === '' ? null : data.starts_on,
            cost_thb: data.cost_thb === '' ? 0 : Number(data.cost_thb),
        }))
        [id ? 'put' : 'post'](url, {
            preserveScroll: true,
            onSuccess: () => cancelCoverage(),
        });
}

function removeCoverage(item: VehicleCoverage): void {
    if (
        !window.confirm(
            t('Delete this record? Its amount is removed from Finance too.'),
        )
    ) {
        return;
    }

    router.delete(`/vehicles/${props.vehicleId}/coverages/${item.id}`, {
        preserveScroll: true,
        onSuccess: () => {
            if (coverageEditId.value === item.id) {
                cancelCoverage();
            }
        },
    });
}

/** Sets "valid until" one year after the start, the usual term for insurance and road tax. */
function oneYear(): void {
    if (!coverage.starts_on) {
        return;
    }

    const date = new Date(`${coverage.starts_on}T00:00:00Z`);
    date.setUTCFullYear(date.getUTCFullYear() + 1);
    date.setUTCDate(date.getUTCDate() - 1);
    coverage.valid_until = date.toISOString().slice(0, 10);
}
</script>

<template>
    <div class="border-t">
        <section id="documents" class="px-4 py-6 sm:px-6 lg:px-8">
            <p class="text-sm text-muted-foreground">{{ t('Garage') }}</p>
            <h2 class="text-lg font-semibold">{{ t('Documents') }}</h2>
            <p class="mt-1 text-sm text-muted-foreground">
                {{
                    t(
                        'Admin only. Insurance and tax prices are added to Finance automatically.',
                    )
                }}
            </p>

            <!-- Number plate -->
            <dl
                v-if="!documentsEditable"
                class="mt-5 grid max-w-3xl gap-x-6 gap-y-1 text-sm sm:grid-cols-[auto_1fr]"
                data-vehicle-registration-readonly
            >
                <template v-for="field in registrationFields" :key="field.key">
                    <dt class="text-muted-foreground">{{ t(field.label) }}</dt>
                    <dd :class="field.mono ? 'font-mono' : ''">
                        {{ maintenance[field.key] || '—' }}
                    </dd>
                </template>
            </dl>
            <form
                v-else
                class="mt-5 flex flex-wrap items-end gap-3"
                data-vehicle-plate-form
                @submit.prevent="savePlate"
            >
                <label class="grid min-w-56 gap-1 text-sm">
                    <span class="font-medium">{{
                        t('Number plate (Latin)')
                    }}</span>
                    <Input
                        v-model="plate.plate_number"
                        maxlength="40"
                        :placeholder="t('e.g. 1KK 1234 Surat Thani')"
                        data-vehicle-plate-input
                    />
                </label>
                <label class="grid min-w-64 gap-1 text-sm">
                    <span class="font-medium">{{
                        t('Original plate (Thai)')
                    }}</span>
                    <Input
                        v-model="plate.plate_number_th"
                        maxlength="80"
                        lang="th"
                        placeholder="1กข 1234 สุราษฎร์ธานี"
                        :title="t('Exactly as on the plate, with the province')"
                        data-vehicle-plate-th-input
                    />
                </label>
                <label class="grid min-w-56 gap-1 text-sm">
                    <span class="font-medium">{{ t('Chassis number') }}</span>
                    <Input
                        v-model="plate.chassis_number"
                        maxlength="40"
                        class="font-mono uppercase placeholder:font-sans placeholder:normal-case"
                        :placeholder="t('From the green book')"
                        data-vehicle-chassis-input
                    />
                </label>
                <label class="grid min-w-56 gap-1 text-sm">
                    <span class="font-medium">{{ t('Engine number') }}</span>
                    <Input
                        v-model="plate.engine_number"
                        maxlength="40"
                        class="font-mono uppercase placeholder:font-sans placeholder:normal-case"
                        :placeholder="t('From the green book')"
                        data-vehicle-engine-input
                    />
                </label>
                <Button
                    type="submit"
                    variant="outline"
                    :disabled="plate.processing || !plate.isDirty"
                    ><Save />{{ t('Save') }}</Button
                >
                <InputError
                    class="w-full"
                    :message="plate.errors.plate_number"
                />
                <InputError
                    class="w-full"
                    :message="plate.errors.plate_number_th"
                />
                <InputError
                    class="w-full"
                    :message="plate.errors.chassis_number"
                />
                <InputError
                    class="w-full"
                    :message="plate.errors.engine_number"
                />
            </form>
            <div class="mt-8 max-w-3xl">
                <!-- Insurance and taxes -->
                <div class="min-w-0" data-vehicle-coverages>
                    <h3 class="font-semibold">
                        {{ t('Insurance and taxes') }}
                    </h3>

                    <form
                        v-if="documentsEditable"
                        class="mt-3 grid gap-2 rounded-lg border p-3 sm:grid-cols-2"
                        data-vehicle-coverage-form
                        @submit.prevent="submitCoverage"
                    >
                        <label class="grid gap-1 text-xs">
                            <span class="text-muted-foreground">{{
                                t('Type')
                            }}</span>
                            <AdminSelect
                                v-model="coverage.kind"
                                :options="kindOptions"
                                :aria-label="t('Type')"
                            />
                            <InputError :message="coverage.errors.kind" />
                        </label>
                        <label class="grid gap-1 text-xs">
                            <span class="text-muted-foreground">{{
                                t('Cost, THB')
                            }}</span>
                            <Input
                                v-model="coverage.cost_thb"
                                type="number"
                                min="0"
                                inputmode="numeric"
                            />
                            <InputError :message="coverage.errors.cost_thb" />
                        </label>
                        <label class="grid gap-1 text-xs">
                            <span class="text-muted-foreground">{{
                                t('Valid from')
                            }}</span>
                            <Input v-model="coverage.starts_on" type="date" />
                            <InputError :message="coverage.errors.starts_on" />
                        </label>
                        <label class="grid gap-1 text-xs">
                            <span
                                class="flex justify-between text-muted-foreground"
                                >{{ t('Valid until')
                                }}<button
                                    type="button"
                                    class="text-primary hover:underline"
                                    @click="oneYear"
                                >
                                    {{ t('+1 year') }}
                                </button></span
                            >
                            <Input
                                v-model="coverage.valid_until"
                                type="date"
                                required
                            />
                            <InputError
                                :message="coverage.errors.valid_until"
                            />
                        </label>
                        <label class="grid gap-1 text-xs">
                            <span class="text-muted-foreground">{{
                                t('Company')
                            }}</span>
                            <Input
                                v-model="coverage.provider"
                                maxlength="120"
                            />
                            <InputError :message="coverage.errors.provider" />
                        </label>
                        <label class="grid gap-1 text-xs">
                            <span class="text-muted-foreground">{{
                                t('Policy / receipt number')
                            }}</span>
                            <Input
                                v-model="coverage.policy_number"
                                maxlength="80"
                            />
                            <InputError
                                :message="coverage.errors.policy_number"
                            />
                        </label>
                        <label class="grid gap-1 text-xs sm:col-span-2">
                            <span class="text-muted-foreground">{{
                                t('Note')
                            }}</span>
                            <Input v-model="coverage.note" maxlength="500" />
                            <InputError :message="coverage.errors.note" />
                        </label>
                        <div class="flex gap-2 sm:col-span-2">
                            <Button
                                type="submit"
                                :disabled="coverage.processing"
                                ><component
                                    :is="coverageEditId ? Save : Plus"
                                />{{
                                    coverageEditId ? t('Save') : t('Add')
                                }}</Button
                            >
                            <Button
                                v-if="coverageEditId"
                                type="button"
                                variant="ghost"
                                @click="cancelCoverage"
                                ><X />{{ t('Cancel') }}</Button
                            >
                        </div>
                    </form>

                    <p
                        v-if="maintenance.coverages.length === 0"
                        class="mt-3 text-sm text-muted-foreground"
                    >
                        {{ t('No insurance or tax records yet.') }}
                    </p>
                    <ul v-else class="mt-3 divide-y rounded-lg border">
                        <li
                            v-for="item in maintenance.coverages"
                            :key="item.id"
                            class="flex items-start gap-3 px-3 py-2.5 text-sm"
                            :class="{
                                'bg-primary/5': coverageEditId === item.id,
                            }"
                            data-vehicle-coverage
                        >
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-medium">{{
                                        t(kindLabels[item.kind])
                                    }}</span>
                                    <VehicleCoverageBadge :coverage="item" />
                                </div>
                                <p class="text-xs text-muted-foreground">
                                    <span v-if="item.starts_on"
                                        >{{ formatDate(item.starts_on) }} –
                                    </span>
                                    {{ formatDate(item.valid_until) }}
                                    <span v-if="item.provider">
                                        · {{ item.provider }}</span
                                    >
                                    <span v-if="item.policy_number">
                                        · № {{ item.policy_number }}</span
                                    >
                                </p>
                                <p v-if="item.note" class="text-xs break-words">
                                    {{ item.note }}
                                </p>
                            </div>
                            <span
                                v-if="item.cost_thb"
                                class="shrink-0 font-medium tabular-nums"
                                >{{ formatMoney(item.cost_thb) }}</span
                            >
                            <div
                                v-if="documentsEditable"
                                class="flex shrink-0 gap-0.5"
                            >
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    class="size-7"
                                    :title="t('Edit')"
                                    @click="editCoverage(item)"
                                    ><Pencil class="size-3.5"
                                /></Button>
                                <Button
                                    v-if="canDeleteRecords"
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    class="size-7"
                                    :title="t('Delete')"
                                    @click="removeCoverage(item)"
                                    ><Trash2 class="size-3.5"
                                /></Button>
                            </div>
                        </li>
                    </ul>
                </div>
            </div>
        </section>

        <section id="maintenance" class="border-t px-4 py-6 sm:px-6 lg:px-8">
            <h2 class="text-lg font-semibold">{{ t('Maintenance') }}</h2>
            <p class="mt-1 text-sm text-muted-foreground">
                {{
                    t(
                        'Admin only. Service costs are added to Finance automatically.',
                    )
                }}
            </p>

            <VehicleMileageLog
                :vehicle-id="vehicleId"
                :maintenance="maintenance"
            />

            <div class="mt-8 max-w-3xl">
                <!-- Service log -->
                <div class="min-w-0" data-maintenance-records>
                    <div class="flex items-baseline justify-between gap-3">
                        <h3 class="font-semibold">{{ t('Service log') }}</h3>
                        <p class="text-sm text-muted-foreground">
                            {{ t('Total') }}:
                            <span
                                class="font-medium text-foreground tabular-nums"
                                >{{
                                    formatMoney(
                                        maintenance.summary.total_cost_thb,
                                    )
                                }}</span
                            >
                        </p>
                    </div>

                    <form
                        class="mt-3 grid gap-2 rounded-lg border p-3 sm:grid-cols-2"
                        data-maintenance-record-form
                        @submit.prevent="submitRecord"
                    >
                        <label class="grid gap-1 text-xs">
                            <span class="text-muted-foreground">{{
                                t('Date')
                            }}</span>
                            <Input
                                v-model="record.entry_on"
                                type="date"
                                required
                            />
                            <InputError :message="record.errors.entry_on" />
                        </label>
                        <label class="grid gap-1 text-xs">
                            <span class="text-muted-foreground">{{
                                t('Type')
                            }}</span>
                            <AdminSelect
                                v-model="record.item"
                                :options="itemOptions"
                                :placeholder="t('Choose')"
                                :aria-label="t('Type')"
                            />
                            <InputError :message="record.errors.item" />
                        </label>
                        <label class="grid gap-1 text-xs sm:col-span-2">
                            <span class="text-muted-foreground">{{
                                t('Details (optional)')
                            }}</span>
                            <Input
                                v-model="record.note"
                                maxlength="500"
                                :placeholder="
                                    t(
                                        'e.g. Motul 10W-40, new tire IRC, brake pads',
                                    )
                                "
                            />
                            <InputError :message="record.errors.note" />
                        </label>
                        <label class="grid gap-1 text-xs">
                            <span class="text-muted-foreground">{{
                                t('Cost, THB')
                            }}</span>
                            <Input
                                v-model="record.amount_thb"
                                type="number"
                                min="0"
                                inputmode="numeric"
                                required
                            />
                            <InputError :message="record.errors.amount_thb" />
                        </label>
                        <label class="grid gap-1 text-xs">
                            <span class="text-muted-foreground">{{
                                t('Odometer, km')
                            }}</span>
                            <Input
                                v-model="record.odometer_km"
                                type="number"
                                min="0"
                                inputmode="numeric"
                            />
                            <InputError :message="record.errors.odometer_km" />
                        </label>
                        <div class="flex gap-2 sm:col-span-2">
                            <Button type="submit" :disabled="record.processing"
                                ><component
                                    :is="recordEditId ? Save : Plus"
                                />{{
                                    recordEditId
                                        ? t('Save record')
                                        : t('Add record')
                                }}</Button
                            >
                            <Button
                                v-if="recordEditId"
                                type="button"
                                variant="ghost"
                                @click="cancelRecord"
                                ><X />{{ t('Cancel') }}</Button
                            >
                        </div>
                    </form>

                    <p
                        v-if="maintenance.records.length === 0"
                        class="mt-3 text-sm text-muted-foreground"
                    >
                        {{ t('No service records yet.') }}
                    </p>
                    <ul v-else class="mt-3 divide-y rounded-lg border">
                        <li
                            v-for="item in maintenance.records"
                            :key="item.id"
                            class="flex items-start gap-3 px-3 py-2.5 text-sm"
                            :class="{
                                'bg-primary/5': recordEditId === item.id,
                            }"
                            data-maintenance-record
                        >
                            <div
                                class="w-24 shrink-0 text-xs text-muted-foreground"
                            >
                                {{ formatDate(item.entry_on) }}
                                <p v-if="item.odometer_km !== null">
                                    {{ item.odometer_km.toLocaleString() }}
                                    {{ t('km') }}
                                </p>
                            </div>
                            <div class="min-w-0 flex-1">
                                <p class="text-xs text-muted-foreground">
                                    {{ t(maintenanceItemLabels[item.item]) }}
                                </p>
                                <p class="break-words">{{ item.note }}</p>
                            </div>
                            <span class="shrink-0 font-medium tabular-nums">{{
                                formatMoney(item.amount_thb)
                            }}</span>
                            <div class="flex shrink-0 gap-0.5">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    class="size-7"
                                    :title="t('Edit')"
                                    @click="editRecord(item)"
                                    ><Pencil class="size-3.5"
                                /></Button>
                                <Button
                                    v-if="canDeleteRecords"
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    class="size-7"
                                    :title="t('Delete')"
                                    @click="removeRecord(item)"
                                    ><Trash2 class="size-3.5"
                                /></Button>
                            </div>
                        </li>
                    </ul>
                </div>
            </div>
        </section>
    </div>
</template>
