<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    Bike,
    CircleOff,
    Eye,
    GripVertical,
    Image,
    Pencil,
    PencilLine,
    Plus,
    RotateCcw,
    Search,
    Settings2,
    Tags,
    TriangleAlert,
} from '@lucide/vue';
import { computed, reactive, ref, watch } from 'vue';
import { useMediaQuery } from '@vueuse/core';
import AdminPagination from '@/components/AdminPagination.vue';
import AdminSelect from '@/components/AdminSelect.vue';
import VehicleLifecycleActions from '@/components/vehicles/VehicleLifecycleActions.vue';
import FleetDocumentsCell from '@/components/vehicles/FleetDocumentsCell.vue';
import FleetMaintenanceCell from '@/components/vehicles/FleetMaintenanceCell.vue';
import FleetPrices from '@/components/vehicles/FleetPrices.vue';
import FleetRowEditor from '@/components/vehicles/FleetRowEditor.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useLocale } from '@/composables/useLocale';
import { adminRequest } from '@/lib/adminRequest';
import { formatDateTime } from '@/lib/bookings';
import type {
    CategoryOption,
    PaginatedVehicles,
    PresetOption,
    VehicleListItem,
} from '@/types';

type Filters = {
    tab: 'fleet' | 'archive';
    search: string;
    type: string;
    category_id: number | null;
    state: string;
    visibility: string;
    pricing: string;
    per_page: number;
};

const props = defineProps<{
    vehicles: PaginatedVehicles;
    filters: Filters;
    summary: {
        archived: number;
        total: number;
        active: number;
        visible: number;
        incomplete_pricing: number;
    };
    options: {
        types: string[];
        categories: CategoryOption[];
        pricing_presets: PresetOption[];
    };
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Fleet', href: '/vehicles' }],
    },
});

const filters = reactive<Filters>({ ...props.filters });
const { t } = useLocale();
const page = usePage();
const desktop = useMediaQuery('(min-width: 768px)');
function vehicleHref(id: number): string {
    return `/vehicles/${id}/edit?${new URLSearchParams({ return_to: page.url })}`;
}

function vehiclePricingHref(id: number): string {
    return `${vehicleHref(id)}#pricing`;
}

function vehicleDocumentsHref(id: number): string {
    return `${vehicleHref(id)}#documents`;
}

function vehicleMaintenanceHref(id: number): string {
    return `${vehicleHref(id)}#maintenance`;
}

/** One plate in the list: the Latin one, or the Thai original when only that is filled in. */
function fleetPlate(vehicle: VehicleListItem): string | null {
    return vehicle.plate_number || vehicle.plate_number_th || null;
}

function fleetPlateTitle(vehicle: VehicleListItem): string {
    return vehicle.plate_number && vehicle.plate_number_th
        ? vehicle.plate_number_th
        : t('Number plate');
}

function query(): Record<string, string | number> {
    return Object.fromEntries(
        Object.entries(filters).filter(
            ([, value]) => value !== '' && value !== null && value !== 'all',
        ),
    ) as Record<string, string | number>;
}

function applyFilters(): void {
    router.get('/vehicles', query(), {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}

function resetFilters(): void {
    Object.assign(filters, {
        search: '',
        type: '',
        category_id: null,
        state: 'all',
        visibility: 'all',
        pricing: 'all',
        per_page: 50,
    });
    applyFilters();
}

const editMode = ref(false);
const order = ref<number[]>(props.vehicles.data.map((vehicle) => vehicle.id));
const armed = ref<number | null>(null);
const draggingId = ref<number | null>(null);
const savingOrder = ref(false);
const orderMessage = ref('');
const orderError = ref('');
const rows = computed<VehicleListItem[]>(() =>
    order.value
        .map((id) => props.vehicles.data.find((vehicle) => vehicle.id === id))
        .filter((vehicle): vehicle is VehicleListItem => vehicle !== undefined),
);

watch(
    () => props.vehicles.data,
    (vehicles) => {
        order.value = vehicles.map((vehicle) => vehicle.id);
    },
);

function serverOrder(): string {
    return props.vehicles.data.map((vehicle) => vehicle.id).join(',');
}

function onDragStart(event: DragEvent, id: number): void {
    draggingId.value = id;

    if (event.dataTransfer) {
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', String(id));
    }
}

function onDragOver(event: DragEvent, targetId: number): void {
    const moving = draggingId.value;

    if (moving === null) {
        return;
    }

    event.preventDefault();

    if (moving === targetId) {
        return;
    }

    const box = (event.currentTarget as HTMLElement).getBoundingClientRect();
    const after = event.clientY > box.top + box.height / 2;
    const next = order.value.filter((id) => id !== moving);
    next.splice(next.indexOf(targetId) + (after ? 1 : 0), 0, moving);

    if (next.join(',') !== order.value.join(',')) {
        order.value = next;
    }
}

function onDragEnd(): void {
    draggingId.value = null;
    armed.value = null;

    if (order.value.join(',') !== serverOrder()) {
        void saveOrder();
    }
}

function moveBy(id: number, step: number): void {
    const index = order.value.indexOf(id);
    const target = index + step;

    if (savingOrder.value || target < 0 || target >= order.value.length) {
        return;
    }

    const next = [...order.value];
    [next[index], next[target]] = [next[target], next[index]];
    order.value = next;
    void saveOrder();
}

async function saveOrder(): Promise<void> {
    savingOrder.value = true;
    orderError.value = '';
    orderMessage.value = '';

    try {
        await adminRequest('/vehicles/order', 'PATCH', { ids: order.value });
        orderMessage.value = t('Order saved.');
        router.reload({ only: ['vehicles'] });
    } catch (cause) {
        order.value = props.vehicles.data.map((vehicle) => vehicle.id);
        orderError.value =
            cause instanceof Error && cause.message
                ? cause.message
                : t('Unable to save the order.');
    } finally {
        savingOrder.value = false;
    }
}

function reloadFleet(): void {
    router.reload({ only: ['vehicles', 'summary'] });
}
</script>

<template>
    <Head :title="t('Fleet')" />
    <div class="flex min-w-0 flex-1 flex-col">
        <header
            class="flex flex-col gap-4 border-b px-4 py-5 sm:flex-row sm:items-center sm:justify-between sm:px-6 lg:px-8"
        >
            <div>
                <p class="text-sm text-muted-foreground">
                    {{ t('Catalog and pricing') }}
                </p>
                <h1 class="text-2xl font-semibold">{{ t('Fleet') }}</h1>
            </div>
            <div class="flex flex-wrap gap-2">
                <Button
                    v-if="filters.tab === 'fleet'"
                    type="button"
                    :variant="editMode ? 'default' : 'outline'"
                    :aria-pressed="editMode"
                    data-fleet-edit-mode
                    @click="editMode = !editMode"
                    ><PencilLine />{{
                        editMode ? t('Finish editing') : t('Edit mode')
                    }}</Button
                >
                <Button as-child variant="outline">
                    <Link href="/categories"
                        ><Tags />{{ t('Categories') }}</Link
                    >
                </Button>
                <Button as-child>
                    <Link href="/vehicles/create"
                        ><Plus />{{ t('Add vehicle') }}</Link
                    >
                </Button>
            </div>
        </header>

        <nav
            class="flex gap-2 border-b px-4 py-3 sm:px-6 lg:px-8"
            :aria-label="t('Fleet sections')"
        >
            <Link
                href="/vehicles"
                :aria-current="filters.tab === 'fleet' ? 'page' : undefined"
                class="rounded-md px-4 py-2 text-sm font-medium transition-colors duration-[350ms] ease-in-out motion-reduce:transition-none"
                :class="
                    filters.tab === 'fleet'
                        ? 'bg-primary text-primary-foreground'
                        : 'hover:bg-muted'
                "
                >{{ t('Fleet') }}</Link
            >
            <Link
                href="/vehicles?tab=archive"
                :aria-current="filters.tab === 'archive' ? 'page' : undefined"
                class="rounded-md px-4 py-2 text-sm font-medium transition-colors duration-[350ms] ease-in-out motion-reduce:transition-none"
                :class="
                    filters.tab === 'archive'
                        ? 'bg-primary text-primary-foreground'
                        : 'hover:bg-muted'
                "
                >{{ t('Archive') }} ({{ summary.archived }})</Link
            >
        </nav>

        <section
            v-if="filters.tab === 'fleet'"
            class="grid border-b sm:grid-cols-2 xl:grid-cols-4"
        >
            <div
                class="flex items-center gap-3 border-b px-4 py-4 sm:border-r lg:px-6 xl:border-b-0"
            >
                <Bike class="size-5 text-cyan-700" />
                <div>
                    <p class="text-xs text-muted-foreground">
                        {{ t('Total') }}
                    </p>
                    <p class="text-xl font-semibold tabular-nums">
                        {{ summary.total }}
                    </p>
                </div>
            </div>
            <div
                class="flex items-center gap-3 border-b px-4 py-4 lg:px-6 xl:border-r xl:border-b-0"
            >
                <Settings2 class="size-5 text-emerald-700" />
                <div>
                    <p class="text-xs text-muted-foreground">
                        {{ t('Active') }}
                    </p>
                    <p class="text-xl font-semibold tabular-nums">
                        {{ summary.active }}
                    </p>
                </div>
            </div>
            <div
                class="flex items-center gap-3 border-b px-4 py-4 sm:border-r sm:border-b-0 lg:px-6"
            >
                <Eye class="size-5 text-blue-700" />
                <div>
                    <p class="text-xs text-muted-foreground">
                        {{ t('Published') }}
                    </p>
                    <p class="text-xl font-semibold tabular-nums">
                        {{ summary.visible }}
                    </p>
                </div>
            </div>
            <div class="flex items-center gap-3 px-4 py-4 lg:px-6">
                <TriangleAlert class="size-5 text-amber-700" />
                <div>
                    <p class="text-xs text-muted-foreground">
                        {{ t('Incomplete prices') }}
                    </p>
                    <p class="text-xl font-semibold tabular-nums">
                        {{ summary.incomplete_pricing }}
                    </p>
                </div>
            </div>
        </section>

        <form
            class="grid gap-3 border-b px-4 py-4 sm:grid-cols-2 sm:px-6 lg:px-8 xl:grid-cols-7"
            @submit.prevent="applyFilters"
        >
            <label class="relative sm:col-span-2">
                <span class="sr-only">{{ t('Search fleet') }}</span>
                <Search
                    class="absolute top-2.5 left-3 size-4 text-muted-foreground"
                />
                <Input
                    v-model="filters.search"
                    class="pl-9"
                    :placeholder="t('Name, catalog or inventory code')"
                />
            </label>
            <AdminSelect
                v-model="filters.type"
                class="capitalize"
                :aria-label="t('Vehicle type')"
                :options="[
                    { value: '', label: t('All types') },
                    ...options.types.map((type) => ({
                        value: type,
                        label: t(type),
                    })),
                ]"
            />
            <AdminSelect
                v-model="filters.category_id"
                :aria-label="t('Category')"
                :options="[
                    { value: null, label: t('All categories') },
                    ...options.categories.map((category) => ({
                        value: category.id,
                        label: category.name,
                    })),
                ]"
            />
            <AdminSelect
                v-if="filters.tab === 'fleet'"
                v-model="filters.state"
                :aria-label="t('Active state')"
                :options="[
                    { value: 'all', label: t('Any state') },
                    { value: 'active', label: t('Active') },
                    { value: 'inactive', label: t('Inactive') },
                ]"
            />
            <AdminSelect
                v-if="filters.tab === 'fleet'"
                v-model="filters.visibility"
                :aria-label="t('Visibility')"
                :options="[
                    { value: 'all', label: t('Any visibility') },
                    { value: 'visible', label: t('Published') },
                    { value: 'hidden', label: t('Hidden') },
                ]"
            />
            <AdminSelect
                v-if="filters.tab === 'fleet'"
                v-model="filters.pricing"
                :aria-label="t('Pricing completeness')"
                :options="[
                    { value: 'all', label: t('Any pricing') },
                    { value: 'complete', label: t('Complete prices') },
                    {
                        value: 'incomplete',
                        label: t('Incomplete prices'),
                    },
                ]"
            />
            <div class="flex gap-2 sm:col-span-2 xl:col-start-6">
                <Button type="submit" class="flex-1"
                    ><Search />{{ t('Apply') }}</Button
                >
                <Button
                    type="button"
                    variant="outline"
                    size="icon"
                    :title="t('Reset filters')"
                    @click="resetFilters"
                    ><RotateCcw /><span class="sr-only">{{
                        t('Reset filters')
                    }}</span></Button
                >
            </div>
        </form>

        <section class="min-w-0 flex-1">
            <div
                v-if="vehicles.data.length === 0"
                class="flex min-h-72 flex-col items-center justify-center px-6 text-center"
            >
                <Bike class="mb-3 size-8 text-muted-foreground" />
                <h2 class="font-medium">{{ t('No vehicles found') }}</h2>
                <Button as-child variant="outline" class="mt-4"
                    ><Link href="/vehicles/create"
                        ><Plus />{{ t('Add vehicle') }}</Link
                    ></Button
                >
            </div>
            <template v-else-if="filters.tab === 'archive'">
                <div class="grid gap-4 p-4 sm:p-6 lg:grid-cols-2">
                    <article
                        v-for="vehicle in vehicles.data"
                        :key="vehicle.id"
                        class="space-y-4 rounded-lg border p-4"
                    >
                        <Link
                            :href="vehicleHref(vehicle.id)"
                            class="block font-semibold break-words underline-offset-4 hover:underline"
                            >{{ vehicle.name }}</Link
                        >
                        <p class="text-sm text-muted-foreground">
                            {{
                                vehicle.inventory_code || vehicle.external_code
                            }}
                        </p>
                        <VehicleLifecycleActions :vehicle="vehicle" />
                    </article>
                </div>
                <AdminPagination
                    :paginator="vehicles"
                    :label="t('Fleet pages')"
                />
            </template>
            <template v-else>
                <div
                    class="flex flex-wrap items-center gap-x-4 gap-y-1 border-b px-4 py-2 text-xs text-muted-foreground sm:px-6 lg:px-8"
                >
                    <span class="hidden md:inline">{{
                        t(
                            'Drag a row by its handle to change the order. The same order is used in the bot, on the website and in the booking form.',
                        )
                    }}</span>
                    <span v-if="savingOrder">{{ t('Saving…') }}</span>
                    <span
                        v-else-if="orderError"
                        role="alert"
                        class="text-destructive"
                        >{{ orderError }}</span
                    >
                    <span
                        v-else-if="orderMessage"
                        role="status"
                        class="text-emerald-600"
                        >{{ orderMessage }}</span
                    >
                </div>
                <div class="hidden overflow-x-auto md:block">
                    <table class="w-full min-w-[1180px] text-sm">
                        <thead
                            class="border-b bg-muted/35 text-left text-xs text-muted-foreground"
                        >
                            <tr>
                                <th class="w-8 py-3 pl-2">
                                    <span class="sr-only">{{
                                        t('Order')
                                    }}</span>
                                </th>
                                <th
                                    class="px-4 py-3 font-medium lg:px-6"
                                    :colspan="editMode ? 3 : 1"
                                >
                                    {{ t('Vehicle') }}
                                </th>
                                <th
                                    v-if="!editMode"
                                    class="px-4 py-3 font-medium"
                                >
                                    {{ t('Documents') }}
                                </th>
                                <th
                                    v-if="!editMode"
                                    class="px-4 py-3 font-medium"
                                >
                                    {{ t('Maintenance') }}
                                </th>
                                <th
                                    v-if="!editMode"
                                    class="px-4 py-3 font-medium"
                                >
                                    {{ t('Category') }} · {{ t('State') }}
                                </th>
                                <th class="px-4 py-3 font-medium">
                                    {{ t('Pricing') }}
                                </th>
                                <th class="px-4 py-3 text-right font-medium">
                                    {{ t('History') }}
                                </th>
                                <th class="px-4 py-3 font-medium">
                                    {{ t('Updated') }}
                                </th>
                                <th class="w-14 px-4 py-3">
                                    <span class="sr-only">{{
                                        t('Actions')
                                    }}</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <template v-for="vehicle in rows" :key="vehicle.id"
                                ><tr
                                    class="vehicle-icon-row hover:bg-muted/25"
                                    :class="{
                                        'bg-primary/5 opacity-60':
                                            draggingId === vehicle.id,
                                    }"
                                    :draggable="armed === vehicle.id"
                                    :data-fleet-row="vehicle.id"
                                    @dragstart="onDragStart($event, vehicle.id)"
                                    @dragover="onDragOver($event, vehicle.id)"
                                    @drop.prevent
                                    @dragend="onDragEnd"
                                >
                                    <td class="py-3 pl-2 align-middle">
                                        <button
                                            type="button"
                                            class="grid size-7 cursor-grab place-items-center rounded text-muted-foreground hover:bg-muted hover:text-foreground active:cursor-grabbing disabled:opacity-40"
                                            :title="
                                                t(
                                                    'Drag to reorder. Arrow keys move one place.',
                                                )
                                            "
                                            :aria-label="
                                                t('Move :name', {
                                                    name: vehicle.name,
                                                })
                                            "
                                            :disabled="savingOrder"
                                            data-fleet-drag-handle
                                            @pointerdown="armed = vehicle.id"
                                            @pointerup="armed = null"
                                            @keydown.up.prevent="
                                                moveBy(vehicle.id, -1)
                                            "
                                            @keydown.down.prevent="
                                                moveBy(vehicle.id, 1)
                                            "
                                        >
                                            <GripVertical class="size-4" />
                                        </button>
                                    </td>
                                    <td
                                        v-if="editMode"
                                        colspan="3"
                                        class="px-4 py-3 lg:px-6"
                                    >
                                        <FleetRowEditor
                                            :vehicle="vehicle"
                                            :categories="options.categories"
                                            :presets="options.pricing_presets"
                                            @saved="reloadFleet"
                                        />
                                    </td>
                                    <td v-else class="px-4 py-3 lg:px-6">
                                        <div class="flex items-center gap-3">
                                            <div
                                                class="vehicle-icon-glow relative grid h-18 w-24 shrink-0 place-items-center overflow-hidden rounded-md border bg-black"
                                            >
                                                <img
                                                    v-if="vehicle.icon_url"
                                                    :src="vehicle.icon_url"
                                                    alt=""
                                                    class="h-full w-full object-contain"
                                                    data-fleet-vehicle-icon
                                                />
                                                <img
                                                    v-else-if="
                                                        vehicle.primary_photo
                                                    "
                                                    :src="
                                                        vehicle.primary_photo
                                                            .thumbnail_url
                                                    "
                                                    :alt="
                                                        vehicle.primary_photo
                                                            .alt_text ??
                                                        vehicle.name
                                                    "
                                                    class="h-full w-full object-cover"
                                                />
                                                <Image
                                                    v-else
                                                    class="size-5 text-muted-foreground"
                                                />
                                            </div>
                                            <div class="min-w-0">
                                                <Link
                                                    :href="
                                                        vehicleHref(vehicle.id)
                                                    "
                                                    class="font-medium hover:underline"
                                                    >{{ vehicle.name }}</Link
                                                >
                                                <p
                                                    class="truncate text-xs text-muted-foreground"
                                                >
                                                    {{
                                                        vehicle.inventory_code ||
                                                        vehicle.external_code
                                                    }}<span v-if="vehicle.year">
                                                        ·
                                                        {{ vehicle.year }}</span
                                                    >
                                                </p>
                                                <span
                                                    v-if="fleetPlate(vehicle)"
                                                    class="mt-1 inline-block rounded border border-foreground/25 bg-background px-1.5 py-0.5 font-mono text-[11px] leading-none tracking-wide whitespace-nowrap"
                                                    :title="
                                                        fleetPlateTitle(vehicle)
                                                    "
                                                    data-fleet-plate
                                                    >{{
                                                        fleetPlate(vehicle)
                                                    }}</span
                                                >
                                            </div>
                                        </div>
                                    </td>
                                    <td
                                        v-if="!editMode"
                                        class="px-4 py-3 align-top"
                                    >
                                        <FleetDocumentsCell
                                            :coverages="
                                                vehicle.maintenance
                                                    ?.coverages ?? []
                                            "
                                            :chassis-number="
                                                vehicle.chassis_number
                                            "
                                            :engine-number="
                                                vehicle.engine_number
                                            "
                                            :href="
                                                vehicleDocumentsHref(vehicle.id)
                                            "
                                        />
                                    </td>
                                    <td
                                        v-if="!editMode"
                                        class="px-4 py-3 align-top"
                                    >
                                        <FleetMaintenanceCell
                                            :maintenance="vehicle.maintenance"
                                            :href="
                                                vehicleMaintenanceHref(
                                                    vehicle.id,
                                                )
                                            "
                                        />
                                    </td>
                                    <td
                                        v-if="!editMode"
                                        class="max-w-44 px-4 py-3 align-top"
                                        data-fleet-category-state
                                    >
                                        <p class="leading-snug">
                                            {{
                                                vehicle.category?.name ??
                                                t('Uncategorized')
                                            }}
                                        </p>
                                        <p
                                            class="text-xs text-muted-foreground capitalize"
                                        >
                                            {{ t(vehicle.type) }}
                                        </p>
                                        <div
                                            class="mt-1.5 flex flex-wrap gap-1"
                                        >
                                            <span
                                                v-if="vehicle.is_active"
                                                class="rounded border border-emerald-200 bg-emerald-50 px-1.5 py-px text-[11px] text-emerald-800"
                                                >{{ t('Active') }}</span
                                            >
                                            <span
                                                v-else
                                                class="inline-flex items-center gap-1 rounded border px-1.5 py-px text-[11px] text-muted-foreground"
                                                ><CircleOff class="size-3" />{{
                                                    t('Inactive')
                                                }}</span
                                            >
                                            <span
                                                v-if="
                                                    vehicle.is_visible_for_booking
                                                "
                                                class="rounded border border-blue-200 bg-blue-50 px-1.5 py-px text-[11px] text-blue-800"
                                                >{{ t('Published') }}</span
                                            >
                                            <span
                                                v-else
                                                class="rounded border px-1.5 py-px text-[11px] text-muted-foreground"
                                                >{{ t('Hidden') }}</span
                                            >
                                        </div>
                                    </td>
                                    <td class="px-4 py-3">
                                        <span
                                            :class="
                                                vehicle.has_complete_pricing
                                                    ? 'text-emerald-700'
                                                    : 'text-amber-700'
                                            "
                                            class="font-medium tabular-nums"
                                            >{{
                                                vehicle.active_price_tiers_count
                                            }}/15</span
                                        >
                                        <p
                                            class="text-xs text-muted-foreground"
                                        >
                                            {{
                                                t(':count photos', {
                                                    count: vehicle.photos_count,
                                                })
                                            }}
                                        </p>
                                        <div
                                            :id="`fleet-price-trigger-${vehicle.id}`"
                                        ></div>
                                    </td>
                                    <td
                                        class="px-4 py-3 text-right tabular-nums"
                                    >
                                        {{ vehicle.bookings_count }}
                                        <p
                                            class="text-xs text-muted-foreground"
                                        >
                                            {{ t('bookings') }}
                                        </p>
                                    </td>
                                    <td
                                        class="px-4 py-3 text-xs text-muted-foreground"
                                    >
                                        {{ formatDateTime(vehicle.updated_at) }}
                                    </td>
                                    <td class="px-4 py-3">
                                        <Button
                                            as-child
                                            variant="ghost"
                                            size="icon"
                                            :title="t('Edit vehicle')"
                                            ><Link
                                                :href="vehicleHref(vehicle.id)"
                                                ><Pencil /><span
                                                    class="sr-only"
                                                    >{{ t('Edit') }}</span
                                                ></Link
                                            ></Button
                                        >
                                    </td>
                                </tr>
                                <tr>
                                    <td
                                        :id="`fleet-price-row-${vehicle.id}`"
                                        colspan="9"
                                        class="p-0"
                                    ></td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>

                <div class="divide-y md:hidden">
                    <article
                        v-for="vehicle in rows"
                        :key="vehicle.id"
                        class="vehicle-icon-row flex flex-wrap gap-3 px-4 py-4 hover:bg-muted/30"
                    >
                        <FleetRowEditor
                            v-if="editMode"
                            class="w-full"
                            :vehicle="vehicle"
                            :categories="options.categories"
                            :presets="options.pricing_presets"
                            @saved="reloadFleet"
                        />
                        <div
                            v-if="!editMode"
                            class="vehicle-icon-glow relative grid h-21 w-30 shrink-0 place-items-center overflow-hidden rounded-md border bg-black"
                        >
                            <img
                                v-if="vehicle.icon_url"
                                :src="vehicle.icon_url"
                                alt=""
                                class="h-full w-full object-contain"
                                data-fleet-vehicle-icon
                            /><img
                                v-else-if="vehicle.primary_photo"
                                :src="vehicle.primary_photo.thumbnail_url"
                                :alt="
                                    vehicle.primary_photo.alt_text ??
                                    vehicle.name
                                "
                                class="h-full w-full object-cover"
                            /><Image
                                v-else
                                class="size-5 text-muted-foreground"
                            />
                        </div>
                        <div v-if="!editMode" class="min-w-0 flex-1">
                            <div class="flex items-start justify-between gap-2">
                                <Link
                                    :href="vehicleHref(vehicle.id)"
                                    class="truncate font-medium"
                                >
                                    {{ vehicle.name }}
                                </Link>
                                <span
                                    :class="
                                        vehicle.has_complete_pricing
                                            ? 'text-emerald-700'
                                            : 'text-amber-700'
                                    "
                                    class="shrink-0 text-xs font-medium"
                                    >{{
                                        vehicle.active_price_tiers_count
                                    }}/15</span
                                >
                            </div>
                            <p
                                class="mt-0.5 truncate text-sm text-muted-foreground"
                            >
                                {{ vehicle.category?.name ?? vehicle.type }}
                            </p>
                            <div class="mt-2 flex gap-2 text-xs">
                                <span>{{
                                    t(vehicle.is_active ? 'Active' : 'Inactive')
                                }}</span
                                ><span>·</span
                                ><span>{{
                                    vehicle.is_visible_for_booking
                                        ? t('Published')
                                        : t('Hidden')
                                }}</span>
                            </div>
                            <span
                                v-if="fleetPlate(vehicle)"
                                class="mt-2 inline-block rounded border border-foreground/25 px-1.5 py-0.5 font-mono text-[11px] leading-none tracking-wide whitespace-nowrap"
                                :title="fleetPlateTitle(vehicle)"
                                >{{ fleetPlate(vehicle) }}</span
                            >
                            <FleetDocumentsCell
                                class="mt-2"
                                :coverages="
                                    vehicle.maintenance?.coverages ?? []
                                "
                                :chassis-number="vehicle.chassis_number"
                                :engine-number="vehicle.engine_number"
                                :href="vehicleDocumentsHref(vehicle.id)"
                            />
                            <FleetMaintenanceCell
                                class="mt-2"
                                :maintenance="vehicle.maintenance"
                                :href="vehicleMaintenanceHref(vehicle.id)"
                            />
                        </div>
                        <div
                            :id="`fleet-price-mobile-${vehicle.id}`"
                            class="w-full"
                        ></div>
                    </article>
                </div>
                <Teleport
                    v-for="vehicle in vehicles.data"
                    :key="vehicle.id"
                    :to="
                        desktop
                            ? `#fleet-price-trigger-${vehicle.id}`
                            : `#fleet-price-mobile-${vehicle.id}`
                    "
                    defer
                >
                    <FleetPrices
                        :vehicle-id="vehicle.id"
                        :vehicle-name="vehicle.name"
                        :vehicle-edit-href="vehiclePricingHref(vehicle.id)"
                        :panel-target="
                            desktop
                                ? `#fleet-price-row-${vehicle.id}`
                                : undefined
                        "
                        @saved="
                            router.reload({ only: ['vehicles', 'summary'] })
                        "
                    />
                </Teleport>
                <AdminPagination
                    :paginator="vehicles"
                    :label="t('Fleet pages')"
                />
            </template>
        </section>
    </div>
</template>
