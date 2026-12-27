<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import VehicleMaintenancePanel from '@/components/vehicles/VehicleMaintenancePanel.vue';
import { Button } from '@/components/ui/button';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';
import { useLocale } from '@/composables/useLocale';
import type { FleetMaintenanceVehicle, VehicleMaintenance } from '@/types';

defineProps<{
    vehicle: FleetMaintenanceVehicle;
    maintenance: VehicleMaintenance;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Fleet', href: '/fleet-maintenance' }],
    },
});

const { t } = useLocale();
const { canManage } = useAdminCapabilities();
</script>

<template>
    <Head :title="vehicle.name" />
    <div class="flex min-w-0 flex-1 flex-col">
        <header class="flex items-center gap-3 px-4 py-5 sm:px-6 lg:px-8">
            <Button
                as-child
                variant="ghost"
                size="icon"
                :title="t('Back to fleet')"
                ><Link href="/fleet-maintenance"
                    ><ArrowLeft /><span class="sr-only">{{
                        t('Back')
                    }}</span></Link
                ></Button
            >
            <div class="min-w-0">
                <p class="truncate text-sm text-muted-foreground">
                    {{ vehicle.inventory_code || vehicle.external_code
                    }}<span v-if="vehicle.plate_number">
                        · {{ vehicle.plate_number }}</span
                    >
                </p>
                <h1 class="truncate text-2xl font-semibold">
                    {{ vehicle.name }}
                </h1>
            </div>
        </header>
        <VehicleMaintenancePanel
            :key="vehicle.id"
            :vehicle-id="vehicle.id"
            :maintenance="maintenance"
            :documents-editable="canManage"
        />
    </div>
</template>
