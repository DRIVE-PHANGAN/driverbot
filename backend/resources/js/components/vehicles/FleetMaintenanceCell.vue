<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Gauge } from '@lucide/vue';
import { computed } from 'vue';
import { useLocale } from '@/composables/useLocale';
import { formatDate } from '@/lib/bookings';
import { maintenanceItemLabels } from '@/lib/vehicleMaintenance';
import type {
    VehicleMaintenanceRecord,
    VehicleMaintenanceSummary,
} from '@/types';

const props = defineProps<{
    maintenance: VehicleMaintenanceSummary | null | undefined;
    href: string;
}>();

const { t } = useLocale();

/** The list stays short: mileage and the newest records; the full log is on the vehicle page. */
const recent = computed(() => props.maintenance?.recent ?? []);
const total = computed(() => props.maintenance?.records_count ?? 0);

function when(record: VehicleMaintenanceRecord): string {
    return record.odometer_km === null
        ? formatDate(record.entry_on)
        : `${formatDate(record.entry_on)} · ${record.odometer_km.toLocaleString()} ${t('km')}`;
}
</script>

<template>
    <div class="min-w-52 text-xs" data-fleet-maintenance>
        <p
            v-if="maintenance?.mileage"
            class="mb-1 flex items-center gap-1.5"
            data-fleet-mileage
        >
            <Gauge class="size-3.5 text-muted-foreground" />
            <span class="font-semibold tabular-nums">{{
                `${maintenance.mileage.km.toLocaleString()} ${t('km')}`
            }}</span>
            <span class="text-muted-foreground">{{
                formatDate(maintenance.mileage.on)
            }}</span>
        </p>
        <dl
            v-if="recent.length"
            class="grid grid-cols-[auto_1fr] gap-x-2 gap-y-0.5"
        >
            <template v-for="record in recent" :key="record.id">
                <dt class="text-muted-foreground">
                    {{ t(maintenanceItemLabels[record.item]) }}
                </dt>
                <dd
                    class="tabular-nums"
                    :title="record.note ?? ''"
                    data-fleet-maintenance-record
                >
                    {{ when(record) }}
                </dd>
            </template>
        </dl>
        <Link
            v-if="total > recent.length"
            :href="href"
            class="mt-0.5 inline-block text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
            data-fleet-maintenance-more
            >{{ t('All records (:count)', { count: total }) }}</Link
        >
        <Link
            v-else-if="!recent.length"
            :href="href"
            class="text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
            >{{ t('No service yet') }}</Link
        >
    </div>
</template>
