<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Image, Search } from '@lucide/vue';
import { ref } from 'vue';
import FleetDocumentsCell from '@/components/vehicles/FleetDocumentsCell.vue';
import FleetMaintenanceCell from '@/components/vehicles/FleetMaintenanceCell.vue';
import { Input } from '@/components/ui/input';
import { useLocale } from '@/composables/useLocale';
import type {
    FleetMaintenanceVehicle,
    VehicleMaintenanceSummary,
} from '@/types';

const props = defineProps<{
    search: string;
    vehicles: (FleetMaintenanceVehicle & {
        maintenance: VehicleMaintenanceSummary | null;
    })[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Fleet', href: '/fleet-maintenance' }],
    },
});

const { t } = useLocale();
const query = ref(props.search);

function applySearch(): void {
    router.get(
        '/fleet-maintenance',
        query.value.trim() ? { search: query.value.trim() } : {},
        { preserveState: true, replace: true },
    );
}

function href(id: number, section = ''): string {
    return `/fleet-maintenance/${id}${section}`;
}
</script>

<template>
    <Head :title="t('Fleet')" />
    <div class="flex min-w-0 flex-1 flex-col">
        <header class="px-4 py-5 sm:px-6 lg:px-8">
            <p class="text-sm text-muted-foreground">{{ t('Garage') }}</p>
            <h1 class="text-2xl font-semibold">{{ t('Fleet') }}</h1>
            <p class="mt-1 text-sm text-muted-foreground">
                {{
                    t(
                        'Open a vehicle to add a service record or an odometer reading.',
                    )
                }}
            </p>
            <form class="relative mt-4 max-w-md" @submit.prevent="applySearch">
                <Search
                    class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    v-model="query"
                    class="pl-9"
                    :placeholder="t('Name, plate or chassis number')"
                    data-fleet-maintenance-search
                />
            </form>
        </header>

        <p
            v-if="vehicles.length === 0"
            class="px-4 py-8 text-sm text-muted-foreground sm:px-6 lg:px-8"
        >
            {{ t('No vehicles found.') }}
        </p>
        <ul v-else class="divide-y border-t">
            <li
                v-for="vehicle in vehicles"
                :key="vehicle.id"
                class="grid gap-3 px-4 py-4 hover:bg-muted/25 sm:px-6 md:grid-cols-[minmax(16rem,1.2fr)_1fr_1fr] lg:px-8"
                :data-fleet-maintenance-vehicle="vehicle.id"
            >
                <Link
                    :href="href(vehicle.id, '#maintenance')"
                    class="flex min-w-0 items-center gap-3"
                >
                    <div
                        class="vehicle-icon-glow grid h-14 w-20 shrink-0 place-items-center overflow-hidden rounded-md border bg-black"
                    >
                        <img
                            v-if="vehicle.icon_url"
                            :src="vehicle.icon_url"
                            alt=""
                            class="h-full w-full object-contain"
                        />
                        <Image v-else class="size-5 text-muted-foreground" />
                    </div>
                    <div class="min-w-0">
                        <p class="font-medium hover:underline">
                            {{ vehicle.name }}
                        </p>
                        <p class="truncate text-xs text-muted-foreground">
                            {{
                                vehicle.inventory_code || vehicle.external_code
                            }}
                        </p>
                        <span
                            v-if="
                                vehicle.plate_number || vehicle.plate_number_th
                            "
                            class="mt-1 inline-block rounded border border-foreground/25 px-1.5 py-0.5 font-mono text-[11px] leading-none tracking-wide whitespace-nowrap"
                            >{{
                                vehicle.plate_number || vehicle.plate_number_th
                            }}</span
                        >
                    </div>
                </Link>
                <FleetDocumentsCell
                    :coverages="vehicle.maintenance?.coverages ?? []"
                    :chassis-number="vehicle.chassis_number"
                    :engine-number="vehicle.engine_number"
                    :href="href(vehicle.id, '#documents')"
                />
                <FleetMaintenanceCell
                    :maintenance="vehicle.maintenance"
                    :href="href(vehicle.id, '#maintenance')"
                />
            </li>
        </ul>
    </div>
</template>
