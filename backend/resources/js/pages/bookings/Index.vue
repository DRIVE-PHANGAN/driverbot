<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    ArrowDownLeft,
    ArrowUpDown,
    ArrowUpRight,
    Bike,
    CalendarClock,
    Check,
    CheckCircle2,
    Clock3,
    Download,
    Eye,
    FileText,
    Plus,
    RotateCcw,
    Search,
    XCircle,
} from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import BookingDailyAverage from '@/components/bookings/BookingDailyAverage.vue';
import BookingPagination from '@/components/bookings/BookingPagination.vue';
import BookingNextEventChip from '@/components/bookings/BookingNextEventChip.vue';
import BookingStatusBadge from '@/components/bookings/BookingStatusBadge.vue';
import AdminDateInput from '@/components/AdminDateInput.vue';
import AdminSelect from '@/components/AdminSelect.vue';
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
import { Label } from '@/components/ui/label';
import { useLocale } from '@/composables/useLocale';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';
import {
    bookingSourceLabels,
    bookingStatusLabels,
    formatDate,
    formatDateTime,
    formatMoney,
    formatWeekdayDate,
    relativeDayKey,
    shortBookingId,
} from '@/lib/bookings';
import type {
    BookingListItem,
    BookingSource,
    BookingStatus,
    PaginatedBookings,
} from '@/types';

type Filters = {
    search: string;
    scope: string;
    event: string;
    delivery: string;
    status: string;
    source: string;
    vehicle_id: number | null;
    vehicle_type: string;
    starts_from: string;
    starts_to: string;
    documents: string;
    sort: string;
    direction: string;
    per_page: number;
};

const props = defineProps<{
    bookings: PaginatedBookings;
    filters: Filters;
    eventDays: Record<string, { pickups: number; returns: number }>;
    scopeCounts: Record<string, number>;
    today: string;
    summary: {
        pending: number;
        approved: number;
        active: number;
        completed?: number;
        pickups_today: number;
        returns_today: number;
    };
    options: {
        statuses: BookingStatus[];
        sources: BookingSource[];
        vehicle_types: string[];
        vehicles: Array<{ id: number; name: string; type: string }>;
    };
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Bookings', href: '/bookings' }],
    },
});

const filters = reactive<Filters>({ ...props.filters });
const { t } = useLocale();
const { canManage, canCreateBookings } = useAdminCapabilities();
const loading = ref(false);
const quickActionId = ref<string | null>(null);
const quickActionError = ref('');
const cancelTarget = ref<BookingListItem | null>(null);
const cancelForm = useForm({ reason: '' });
const cancelOpen = computed({
    get: () => cancelTarget.value !== null,
    set: (open: boolean) => {
        if (!open) {
            cancelTarget.value = null;
            cancelForm.reset();
            cancelForm.clearErrors();
        }
    },
});
let stopStart: (() => void) | undefined;
let stopFinish: (() => void) | undefined;

onMounted(() => {
    stopStart = router.on('start', () => (loading.value = true));
    stopFinish = router.on('finish', () => (loading.value = false));
});

onBeforeUnmount(() => {
    stopStart?.();
    stopFinish?.();
});

function query(): Record<string, string | number> {
    return Object.fromEntries(
        Object.entries(filters).filter(
            ([, value]) =>
                value !== '' && value !== null && value !== undefined,
        ),
    ) as Record<string, string | number>;
}

const exportHref = computed(
    () =>
        `/bookings/export.csv?${new URLSearchParams(query() as Record<string, string>).toString()}`,
);

function applyFilters(): void {
    router.get('/bookings', query(), {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}

function setScope(scope: string): void {
    filters.scope = scope;
    filters.status = '';
    // Each tab has its own natural order; the server picks it when no sort is sent.
    filters.sort = '';
    filters.direction = '';
    applyFilters();
}

function resetFilters(): void {
    Object.assign(filters, {
        search: '',
        scope: 'upcoming',
        event: '',
        delivery: '',
        status: '',
        source: '',
        vehicle_id: null,
        vehicle_type: '',
        starts_from: '',
        starts_to: '',
        documents: '',
        sort: '',
        direction: '',
        per_page: 25,
    });
    applyFilters();
}

function sortBy(column: string): void {
    filters.direction =
        filters.sort === column && filters.direction === 'desc'
            ? 'asc'
            : 'desc';
    filters.sort = column;
    applyFilters();
}

function listReturnTo(): string {
    return `${window.location.pathname}${window.location.search}`;
}

function approveFromList(booking: BookingListItem): void {
    quickActionError.value = '';
    quickActionId.value = booking.public_id;
    const query = new URLSearchParams({ return_to: listReturnTo() });

    router.post(
        `/bookings/${booking.public_id}/approve?${query}`,
        {},
        {
            preserveScroll: true,
            preserveState: true,
            onError: (errors) => {
                quickActionError.value = t(
                    Object.values(errors)[0] ?? 'Booking could not be updated.',
                );
            },
            onFinish: () => (quickActionId.value = null),
        },
    );
}

function openCancel(booking: BookingListItem): void {
    cancelForm.reset();
    cancelForm.clearErrors();
    cancelTarget.value = booking;
}

function cancelFromList(): void {
    if (!cancelTarget.value) {
        return;
    }

    const query = new URLSearchParams({ return_to: listReturnTo() });
    cancelForm.post(
        `/bookings/${cancelTarget.value.public_id}/cancel?${query}`,
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => (cancelOpen.value = false),
        },
    );
}

function canCancel(booking: BookingListItem): boolean {
    return ['pending', 'approved', 'active'].includes(booking.status);
}

function formError(errors: object, key: string): string | undefined {
    return (errors as Record<string, string | undefined>)[key];
}

/** Preset tabs. The first six are about the next pickup or return. */
const scopeTabs: Array<{ value: string; label: string; alert?: boolean }> = [
    { value: 'upcoming', label: 'Upcoming' },
    { value: 'today', label: 'Today' },
    { value: 'tomorrow', label: 'Tomorrow' },
    { value: 'week', label: 'This week' },
    { value: 'overdue', label: 'Overdue', alert: true },
    { value: 'requests', label: 'Requests' },
    { value: 'active', label: 'active' },
    { value: 'all', label: 'all' },
    { value: 'archive', label: 'archive' },
];

const groupedByDay = computed(() => props.filters.sort === 'event');

type ListRow =
    | {
          kind: 'day';
          key: string;
          date: string;
          counts: { pickups: number; returns: number } | null;
      }
    | { kind: 'booking'; key: string; booking: BookingListItem };

/** Bookings with a day header before each new day of the next pickup / return. */
const rows = computed<ListRow[]>(() => {
    const result: ListRow[] = [];
    let currentDay: string | null = null;

    for (const booking of props.bookings.data) {
        // A request closed as unavailable has no next event but is shown on its start day.
        const date =
            booking.next_event?.date ??
            (booking.status === 'cancelled_unavailable'
                ? booking.starts_on
                : null);

        if (groupedByDay.value && date && date !== currentDay) {
            currentDay = date;
            result.push({
                kind: 'day',
                key: `day-${date}`,
                date,
                counts: props.eventDays[date] ?? null,
            });
        }

        result.push({
            kind: 'booking',
            key: booking.public_id,
            booking,
        });
    }

    return result;
});

function dayHeading(date: string): string {
    const key = relativeDayKey(date, props.today);

    if (date < props.today) {
        return `${t('Overdue')} · ${formatWeekdayDate(date)}`;
    }

    return key
        ? `${t(key)} · ${formatWeekdayDate(date)}`
        : formatWeekdayDate(date);
}

const tableColumns = computed(() => (canManage.value ? 10 : 9));
</script>

<template>
    <Head :title="t('Bookings')" />

    <div class="flex min-w-0 flex-1 flex-col">
        <header
            class="flex flex-col gap-4 border-b px-4 py-5 sm:flex-row sm:items-center sm:justify-between sm:px-6 lg:px-8"
        >
            <div>
                <p class="text-sm text-muted-foreground">
                    {{ t('Rental operations') }}
                </p>
                <h1 class="text-2xl font-semibold">{{ t('Bookings') }}</h1>
            </div>
            <div class="flex flex-wrap gap-2">
                <Button v-if="canManage" as-child variant="outline">
                    <a :href="exportHref"><Download />{{ t('Export CSV') }}</a>
                </Button>
                <Button v-if="canCreateBookings" as-child>
                    <Link href="/bookings/create">
                        <Plus />
                        {{ t('New booking') }}
                    </Link>
                </Button>
            </div>
        </header>

        <section class="grid border-b sm:grid-cols-2 xl:grid-cols-4">
            <div
                class="flex items-center gap-3 border-b px-4 py-4 sm:border-r lg:px-6 xl:border-b-0"
            >
                <Clock3 class="size-5 text-amber-600" />
                <div>
                    <p class="text-xs text-muted-foreground">
                        {{ t('Pending review') }}
                    </p>
                    <p class="text-xl font-semibold tabular-nums">
                        {{ summary.pending }}
                    </p>
                </div>
            </div>
            <div
                class="flex items-center gap-3 border-b px-4 py-4 lg:px-6 xl:border-r xl:border-b-0"
            >
                <CheckCircle2 class="size-5 text-emerald-600" />
                <div>
                    <p class="text-xs text-muted-foreground">
                        {{ t('Approved') }}
                    </p>
                    <p class="text-xl font-semibold tabular-nums">
                        {{ summary.approved }}
                    </p>
                </div>
            </div>
            <div
                class="flex items-center gap-3 border-b px-4 py-4 sm:border-r sm:border-b-0 lg:px-6"
            >
                <Bike class="size-5 text-cyan-600" />
                <div>
                    <p class="text-xs text-muted-foreground">
                        {{ t('Active rentals') }}
                    </p>
                    <p class="text-xl font-semibold tabular-nums">
                        {{ summary.active }}
                    </p>
                </div>
            </div>
            <div class="flex items-center gap-3 px-4 py-4 lg:px-6">
                <CalendarClock class="size-5 text-violet-600" />
                <div>
                    <p class="text-xs text-muted-foreground">
                        {{ t('Today: pickups / returns') }}
                    </p>
                    <p class="text-xl font-semibold tabular-nums">
                        {{ summary.pickups_today }} /
                        {{ summary.returns_today }}
                    </p>
                </div>
            </div>
        </section>

        <div class="border-b px-4 py-4 sm:px-6 lg:px-8">
            <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                <div class="-mx-1 flex max-w-full overflow-x-auto px-1 pb-1">
                    <div
                        class="inline-flex shrink-0 rounded-md border bg-muted/30 p-0.5"
                        role="group"
                        :aria-label="t('Bookings view')"
                    >
                        <button
                            v-for="tab in scopeTabs"
                            :key="tab.value"
                            type="button"
                            class="flex h-8 items-center gap-1.5 rounded px-3 text-sm font-medium whitespace-nowrap transition-colors duration-350 motion-reduce:transition-none"
                            :aria-pressed="filters.scope === tab.value"
                            :data-scope-tab="tab.value"
                            :class="
                                filters.scope === tab.value
                                    ? 'bg-background shadow-xs'
                                    : 'text-muted-foreground hover:text-foreground'
                            "
                            @click="setScope(tab.value)"
                        >
                            <span class="first-letter:uppercase">{{
                                t(tab.label)
                            }}</span>
                            <span
                                v-if="scopeCounts[tab.value] !== undefined"
                                class="rounded-full px-1.5 text-xs tabular-nums"
                                :class="
                                    tab.alert && scopeCounts[tab.value] > 0
                                        ? 'bg-rose-500/15 text-rose-700 dark:text-rose-300'
                                        : 'bg-muted text-muted-foreground'
                                "
                                >{{ scopeCounts[tab.value] }}</span
                            >
                        </button>
                    </div>
                </div>
                <p class="text-sm text-muted-foreground">
                    {{ t('Results count', { count: bookings.total }) }}
                </p>
            </div>

            <div
                class="mb-4 flex flex-wrap items-center justify-between gap-2 text-sm"
            >
                <p class="text-muted-foreground">
                    {{ t('Completed rentals are saved in the archive.') }}
                </p>
                <Link
                    href="/bookings?scope=archive&status=completed"
                    data-completed-history-link
                    class="rounded-sm font-medium underline underline-offset-4 transition-colors duration-350 hover:text-primary focus-visible:outline-2 focus-visible:outline-ring motion-reduce:transition-none"
                >
                    {{ t('Completed rentals') }}
                    <span v-if="summary.completed !== undefined">
                        ({{ summary.completed }})
                    </span>
                </Link>
            </div>

            <form
                class="grid gap-3 md:grid-cols-2 xl:grid-cols-6"
                @submit.prevent="applyFilters"
            >
                <label class="relative md:col-span-2">
                    <span class="sr-only">{{ t('Search bookings') }}</span>
                    <Search
                        class="absolute top-2.5 left-3 size-4 text-muted-foreground"
                    />
                    <Input
                        v-model="filters.search"
                        class="pl-9"
                        :placeholder="t('ID, customer, phone or vehicle')"
                    />
                </label>
                <AdminSelect
                    v-model="filters.event"
                    :aria-label="t('Event type')"
                    data-filter-event
                    :options="[
                        { value: '', label: t('Pickups and returns') },
                        { value: 'pickup', label: t('Pickups only') },
                        { value: 'return', label: t('Returns only') },
                    ]"
                />
                <AdminSelect
                    v-model="filters.delivery"
                    :aria-label="t('Delivery')"
                    data-filter-delivery
                    :options="[
                        { value: '', label: t('With or without delivery') },
                        { value: 'yes', label: t('Delivery only') },
                        { value: 'no', label: t('No delivery') },
                    ]"
                />
                <AdminSelect
                    v-model="filters.status"
                    :aria-label="t('Status')"
                    :options="[
                        { value: '', label: t('All statuses') },
                        ...options.statuses.map((status) => ({
                            value: status,
                            label: t(bookingStatusLabels[status]),
                        })),
                    ]"
                />
                <AdminSelect
                    v-model="filters.vehicle_id"
                    :aria-label="t('Vehicle')"
                    :options="[
                        { value: null, label: t('All vehicles') },
                        ...options.vehicles.map((vehicle) => ({
                            value: vehicle.id,
                            label: vehicle.name,
                        })),
                    ]"
                />
                <AdminSelect
                    v-model="filters.source"
                    :aria-label="t('Source')"
                    :options="[
                        { value: '', label: t('All sources') },
                        ...options.sources.map((source) => ({
                            value: source,
                            label: t(bookingSourceLabels[source]),
                        })),
                    ]"
                />
                <AdminSelect
                    v-if="canManage"
                    v-model="filters.documents"
                    :aria-label="t('Documents')"
                    :options="[
                        { value: '', label: t('Any documents') },
                        { value: 'yes', label: t('Has documents') },
                        { value: 'no', label: t('No documents') },
                    ]"
                />
                <label>
                    <span class="mb-1 block text-xs text-muted-foreground">{{
                        t('From')
                    }}</span>
                    <AdminDateInput v-model="filters.starts_from" />
                </label>
                <label>
                    <span class="mb-1 block text-xs text-muted-foreground">{{
                        t('To')
                    }}</span>
                    <AdminDateInput v-model="filters.starts_to" />
                </label>
                <AdminSelect
                    v-model="filters.vehicle_type"
                    class="self-end"
                    :aria-label="t('Vehicle type')"
                    :options="[
                        { value: '', label: t('All vehicle types') },
                        ...options.vehicle_types.map((type) => ({
                            value: type,
                            label: t(type),
                        })),
                    ]"
                />
                <AdminSelect
                    v-model="filters.per_page"
                    class="self-end"
                    :aria-label="t('Rows per page')"
                    :options="[
                        { value: 15, label: t('Rows count', { count: 15 }) },
                        { value: 25, label: t('Rows count', { count: 25 }) },
                        { value: 50, label: t('Rows count', { count: 50 }) },
                    ]"
                />
                <div class="flex items-end gap-2 xl:col-span-2 xl:justify-end">
                    <Button
                        type="submit"
                        :disabled="loading"
                        class="flex-1 xl:flex-none"
                    >
                        <Search />
                        {{ t('Apply') }}
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        size="icon"
                        :title="t('Reset filters')"
                        @click="resetFilters"
                    >
                        <RotateCcw />
                        <span class="sr-only">{{ t('Reset filters') }}</span>
                    </Button>
                </div>
            </form>
        </div>

        <section
            class="min-w-0 flex-1"
            :class="loading ? 'opacity-60' : ''"
            aria-live="polite"
        >
            <p
                v-if="quickActionError"
                class="border-b bg-destructive/10 px-4 py-3 text-sm text-destructive sm:px-6 lg:px-8"
            >
                {{ quickActionError }}
            </p>
            <div
                v-if="bookings.data.length === 0"
                class="flex min-h-72 flex-col items-center justify-center px-6 text-center"
            >
                <CalendarClock class="mb-3 size-8 text-muted-foreground" />
                <h2 class="font-medium">{{ t('No bookings found') }}</h2>
                <p class="mt-1 text-sm text-muted-foreground">
                    {{
                        canManage
                            ? t(
                                  'Change the filters or create a manual booking.',
                              )
                            : t('Change the filters.')
                    }}
                </p>
                <Button
                    v-if="canCreateBookings"
                    as-child
                    variant="outline"
                    class="mt-4"
                >
                    <Link href="/bookings/create"
                        ><Plus />{{ t('New booking') }}</Link
                    >
                </Button>
            </div>

            <template v-else>
                <div class="hidden overflow-x-auto md:block">
                    <table class="w-full min-w-[1480px] text-sm">
                        <thead
                            class="border-b bg-muted/35 text-left text-xs text-muted-foreground"
                        >
                            <tr>
                                <th class="px-4 py-3 font-medium lg:px-6">
                                    {{ t('Booking') }}
                                </th>
                                <th class="px-4 py-3 font-medium">
                                    <button
                                        class="flex items-center gap-1 hover:text-foreground"
                                        @click="sortBy('status')"
                                    >
                                        {{ t('Status') }}
                                        <ArrowUpDown class="size-3" />
                                    </button>
                                </th>
                                <th class="px-4 py-3 font-medium">
                                    {{ t('Customer') }}
                                </th>
                                <th class="px-4 py-3 font-medium">
                                    <button
                                        class="flex items-center gap-1 hover:text-foreground"
                                        @click="sortBy('vehicle')"
                                    >
                                        {{ t('Vehicle') }}
                                        <ArrowUpDown class="size-3" />
                                    </button>
                                </th>
                                <th class="px-4 py-3 font-medium">
                                    <button
                                        class="flex items-center gap-1 hover:text-foreground"
                                        @click="sortBy('starts_on')"
                                    >
                                        {{ t('Rental dates') }}
                                        <ArrowUpDown class="size-3" />
                                    </button>
                                    <button
                                        class="mt-1 flex items-center gap-1 font-normal hover:text-foreground"
                                        :class="
                                            filters.sort === 'event'
                                                ? 'text-foreground'
                                                : ''
                                        "
                                        data-sort-event
                                        @click="sortBy('event')"
                                    >
                                        {{ t('Next pickup / return') }}
                                        <ArrowUpDown class="size-3" />
                                    </button>
                                </th>
                                <th
                                    v-if="canManage"
                                    class="px-4 py-3 text-right font-medium"
                                >
                                    {{ t('Final price') }}
                                </th>
                                <th class="px-4 py-3 font-medium">
                                    {{ t('Notes') }}
                                </th>
                                <th class="px-4 py-3 font-medium">
                                    {{ t('Source') }}
                                </th>
                                <th class="px-4 py-3 font-medium">
                                    <button
                                        class="flex items-center gap-1 hover:text-foreground"
                                        @click="sortBy('created_at')"
                                    >
                                        {{ t('Records') }}
                                        <ArrowUpDown class="size-3" />
                                    </button>
                                </th>
                                <th
                                    class="sticky right-0 z-10 border-l bg-muted px-4 py-3 text-right font-medium"
                                >
                                    {{ t('Actions') }}
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <template v-for="row in rows" :key="row.key">
                                <tr
                                    v-if="row.kind === 'day'"
                                    class="bg-muted/20"
                                    data-booking-day-row
                                >
                                    <td
                                        :colspan="tableColumns"
                                        class="px-4 py-2 text-xs font-semibold lg:px-6"
                                        :class="
                                            row.date < today
                                                ? 'text-rose-600'
                                                : 'text-muted-foreground'
                                        "
                                    >
                                        <span class="capitalize">{{
                                            dayHeading(row.date)
                                        }}</span>
                                        <span
                                            v-if="row.counts"
                                            class="ml-2 font-normal tabular-nums"
                                        >
                                            <ArrowUpRight
                                                class="inline size-3.5 text-violet-600"
                                            />
                                            {{
                                                t('Pickups: :count', {
                                                    count: row.counts.pickups,
                                                })
                                            }}
                                            ·
                                            <ArrowDownLeft
                                                class="inline size-3.5 text-cyan-600"
                                            />
                                            {{
                                                t('Returns: :count', {
                                                    count: row.counts.returns,
                                                })
                                            }}
                                        </span>
                                    </td>
                                </tr>
                                <template v-else>
                                    <tr
                                        v-for="booking in row.kind === 'booking'
                                            ? [row.booking]
                                            : []"
                                        :key="booking.public_id"
                                        class="group hover:bg-muted/25"
                                    >
                                        <td class="px-4 py-3 lg:px-6">
                                            <Link
                                                :href="`/bookings/${booking.public_id}`"
                                                class="font-mono text-xs font-semibold hover:underline"
                                            >
                                                #{{
                                                    shortBookingId(
                                                        booking.public_id,
                                                    )
                                                }}
                                            </Link>
                                            <Link
                                                v-if="booking.vehicle.icon_url"
                                                :href="`/bookings/${booking.public_id}`"
                                                class="mt-1.5 block"
                                                tabindex="-1"
                                                aria-hidden="true"
                                            >
                                                <span
                                                    class="vehicle-icon-glow vehicle-icon-glow--grow-right relative grid h-21 w-32 place-items-center overflow-hidden rounded-md border bg-black"
                                                >
                                                    <img
                                                        :src="
                                                            booking.vehicle
                                                                .icon_url
                                                        "
                                                        alt=""
                                                        loading="lazy"
                                                        width="126"
                                                        height="84"
                                                        class="h-full w-full object-contain"
                                                        data-booking-vehicle-icon
                                                    />
                                                </span>
                                            </Link>
                                        </td>
                                        <td class="px-4 py-3">
                                            <BookingStatusBadge
                                                :status="booking.status"
                                            />
                                        </td>
                                        <td class="px-4 py-3">
                                            <p class="font-medium">
                                                {{ booking.customer.name }}
                                            </p>
                                            <p
                                                class="mt-0.5 text-xs text-muted-foreground"
                                            >
                                                {{
                                                    booking.customer.phone ||
                                                    t('No phone')
                                                }}
                                            </p>
                                            <p
                                                v-if="booking.customer.telegram"
                                                class="mt-0.5 text-xs text-muted-foreground"
                                            >
                                                {{ booking.customer.telegram }}
                                            </p>
                                        </td>
                                        <td class="px-4 py-3">
                                            <p class="font-medium">
                                                {{ booking.vehicle.name }}
                                            </p>
                                            <p
                                                v-if="booking.swap"
                                                class="mt-0.5 text-xs text-amber-700"
                                            >
                                                🔁
                                                {{
                                                    t('Rental with a bike swap')
                                                }}
                                            </p>
                                            <p
                                                class="mt-0.5 text-xs text-muted-foreground capitalize"
                                            >
                                                {{ t(booking.vehicle.type) }}
                                            </p>
                                        </td>
                                        <td class="px-4 py-3 tabular-nums">
                                            <p>
                                                {{
                                                    formatDate(
                                                        booking.starts_on,
                                                    )
                                                }}
                                                –
                                                {{
                                                    formatDate(booking.ends_on)
                                                }}
                                            </p>
                                            <p
                                                class="mt-0.5 text-xs text-muted-foreground"
                                            >
                                                {{
                                                    t('Days count', {
                                                        count: booking.total_days,
                                                    })
                                                }}<span
                                                    v-if="booking.pickup_time"
                                                >
                                                    ·
                                                    {{
                                                        booking.pickup_time
                                                    }}</span
                                                ><span
                                                    v-if="booking.return_time"
                                                >
                                                    →
                                                    {{
                                                        booking.return_time
                                                    }}</span
                                                >
                                            </p>
                                            <BookingNextEventChip
                                                v-if="booking.next_event"
                                                :event="booking.next_event"
                                                :today="today"
                                                class="mt-1.5"
                                            />
                                            <p
                                                v-if="
                                                    booking.next_event
                                                        ?.delivery_address
                                                "
                                                class="mt-1 max-w-56 truncate text-xs text-amber-700 dark:text-amber-300"
                                                :title="
                                                    booking.next_event
                                                        .delivery_address
                                                "
                                            >
                                                {{
                                                    booking.next_event
                                                        .delivery_address
                                                }}
                                            </p>
                                        </td>
                                        <td
                                            v-if="canManage"
                                            class="px-4 py-3 text-right font-medium tabular-nums"
                                        >
                                            <template v-if="booking.price">
                                                {{
                                                    formatMoney(
                                                        booking.price
                                                            .final_total,
                                                        booking.price.currency,
                                                    )
                                                }}
                                                <BookingDailyAverage
                                                    :total="
                                                        booking.price
                                                            .final_total
                                                    "
                                                    :days="booking.total_days"
                                                    :currency="
                                                        booking.price.currency
                                                    "
                                                    class="mt-2 text-left font-normal"
                                                />
                                                <span
                                                    v-if="
                                                        booking.price
                                                            .pricing_source ===
                                                        'manual_override'
                                                    "
                                                    class="block text-xs font-normal text-amber-700"
                                                    >{{ t('Adjusted') }}</span
                                                >
                                                <span
                                                    v-if="
                                                        Number(
                                                            booking.price
                                                                .calculated_total,
                                                        ) !==
                                                        booking.price
                                                            .final_total
                                                    "
                                                    class="block text-xs font-normal text-muted-foreground"
                                                >
                                                    {{ t('Calculated') }}
                                                    {{
                                                        formatMoney(
                                                            booking.price
                                                                .calculated_total,
                                                            booking.price
                                                                .currency,
                                                        )
                                                    }}
                                                </span>
                                            </template>
                                            <span v-else>—</span>
                                        </td>
                                        <td class="max-w-56 px-4 py-3 text-xs">
                                            <p
                                                v-if="booking.client_comment"
                                                class="truncate"
                                                :title="booking.client_comment"
                                            >
                                                {{ t('Client') }}:
                                                {{ booking.client_comment }}
                                            </p>
                                            <p
                                                v-if="booking.admin_note"
                                                class="mt-0.5 truncate text-muted-foreground"
                                                :title="booking.admin_note"
                                            >
                                                {{ t('Internal') }}:
                                                {{ booking.admin_note }}
                                            </p>
                                            <p
                                                v-if="
                                                    canManage &&
                                                    booking.deposit_note
                                                "
                                                class="mt-0.5 truncate text-muted-foreground"
                                                :title="booking.deposit_note"
                                            >
                                                {{ t('Payment') }}:
                                                {{ booking.deposit_note }}
                                            </p>
                                            <span
                                                v-if="
                                                    !booking.client_comment &&
                                                    !booking.admin_note &&
                                                    !booking.deposit_note
                                                "
                                                class="text-muted-foreground"
                                                >—</span
                                            >
                                        </td>
                                        <td
                                            class="px-4 py-3 text-muted-foreground"
                                        >
                                            {{
                                                t(
                                                    bookingSourceLabels[
                                                        booking.source
                                                    ],
                                                )
                                            }}
                                        </td>
                                        <td
                                            class="px-4 py-3 text-xs text-muted-foreground"
                                        >
                                            <span class="block"
                                                >{{ t('Created') }}
                                                {{
                                                    formatDateTime(
                                                        booking.created_at,
                                                    )
                                                }}</span
                                            >
                                            <span class="mt-0.5 block"
                                                >{{ t('Updated') }}
                                                {{
                                                    formatDateTime(
                                                        booking.updated_at,
                                                    )
                                                }}</span
                                            >
                                            <span
                                                v-if="canManage"
                                                class="mt-1 flex items-center gap-1"
                                                ><FileText class="size-3" />{{
                                                    t('Documents')
                                                }}:
                                                {{
                                                    booking.documents_count
                                                        ? t('yes')
                                                        : t('no')
                                                }}</span
                                            >
                                        </td>
                                        <td
                                            class="sticky right-0 border-l bg-background px-4 py-3 group-hover:bg-muted"
                                        >
                                            <div class="flex justify-end gap-1">
                                                <Button
                                                    as-child
                                                    variant="ghost"
                                                    size="icon-sm"
                                                    :title="t('Open booking')"
                                                >
                                                    <Link
                                                        :href="`/bookings/${booking.public_id}`"
                                                    >
                                                        <Eye />
                                                        <span class="sr-only">{{
                                                            t('Open')
                                                        }}</span>
                                                    </Link>
                                                </Button>
                                                <Button
                                                    v-if="
                                                        canManage &&
                                                        booking.status ===
                                                            'pending'
                                                    "
                                                    type="button"
                                                    variant="ghost"
                                                    size="icon-sm"
                                                    :title="
                                                        t('Approve booking')
                                                    "
                                                    :disabled="
                                                        quickActionId ===
                                                        booking.public_id
                                                    "
                                                    @click="
                                                        approveFromList(booking)
                                                    "
                                                >
                                                    <Check />
                                                    <span class="sr-only">{{
                                                        t('Approve')
                                                    }}</span>
                                                </Button>
                                                <Button
                                                    v-if="
                                                        canManage &&
                                                        canCancel(booking)
                                                    "
                                                    type="button"
                                                    variant="ghost"
                                                    size="icon-sm"
                                                    :title="t('Cancel booking')"
                                                    class="text-destructive"
                                                    @click="openCancel(booking)"
                                                >
                                                    <XCircle />
                                                    <span class="sr-only">{{
                                                        t('Cancel')
                                                    }}</span>
                                                </Button>
                                            </div>
                                        </td>
                                    </tr>
                                </template>
                            </template>
                        </tbody>
                    </table>
                </div>

                <div class="divide-y md:hidden">
                    <template v-for="row in rows" :key="row.key">
                        <p
                            v-if="row.kind === 'day'"
                            class="bg-muted/20 px-4 py-2 text-xs font-semibold"
                            :class="
                                row.date < today
                                    ? 'text-rose-600'
                                    : 'text-muted-foreground'
                            "
                            data-booking-day-row
                        >
                            <span class="capitalize">{{
                                dayHeading(row.date)
                            }}</span>
                            <span
                                v-if="row.counts"
                                class="ml-1 font-normal tabular-nums"
                                >·
                                {{
                                    t('Pickups: :count', {
                                        count: row.counts.pickups,
                                    })
                                }}
                                ·
                                {{
                                    t('Returns: :count', {
                                        count: row.counts.returns,
                                    })
                                }}</span
                            >
                        </p>
                        <template v-else>
                            <article
                                v-for="booking in row.kind === 'booking'
                                    ? [row.booking]
                                    : []"
                                :key="booking.public_id"
                            >
                                <Link
                                    :href="`/bookings/${booking.public_id}`"
                                    class="block px-4 py-4 hover:bg-muted/30"
                                >
                                    <div
                                        class="flex items-start justify-between gap-3"
                                    >
                                        <span
                                            v-if="booking.vehicle.icon_url"
                                            class="vehicle-icon-glow vehicle-icon-glow--grow-right relative grid h-18 w-27 shrink-0 place-items-center overflow-hidden rounded-md border bg-black"
                                        >
                                            <img
                                                :src="booking.vehicle.icon_url"
                                                alt=""
                                                loading="lazy"
                                                width="108"
                                                height="72"
                                                class="h-full w-full object-contain"
                                                data-booking-vehicle-icon
                                            />
                                        </span>
                                        <div class="min-w-0 flex-1">
                                            <p class="truncate font-medium">
                                                {{ booking.customer.name }}
                                            </p>
                                            <p
                                                class="mt-0.5 truncate text-sm text-muted-foreground"
                                            >
                                                <span v-if="booking.swap"
                                                    >🔁 </span
                                                >{{ booking.vehicle.name }}
                                            </p>
                                        </div>
                                        <BookingStatusBadge
                                            :status="booking.status"
                                        />
                                    </div>
                                    <div
                                        class="mt-3 flex items-end justify-between gap-3 text-sm"
                                    >
                                        <div>
                                            <p>
                                                {{
                                                    formatDate(
                                                        booking.starts_on,
                                                    )
                                                }}
                                                –
                                                {{
                                                    formatDate(booking.ends_on)
                                                }}
                                            </p>
                                            <p
                                                class="mt-0.5 text-xs text-muted-foreground"
                                            >
                                                #{{
                                                    shortBookingId(
                                                        booking.public_id,
                                                    )
                                                }}
                                                ·
                                                {{
                                                    t('Days count', {
                                                        count: booking.total_days,
                                                    })
                                                }}
                                            </p>
                                            <BookingNextEventChip
                                                v-if="booking.next_event"
                                                :event="booking.next_event"
                                                :today="today"
                                                class="mt-1.5"
                                            />
                                        </div>
                                        <div
                                            v-if="canManage"
                                            class="shrink-0 text-right"
                                        >
                                            <p
                                                class="font-semibold tabular-nums"
                                            >
                                                {{
                                                    booking.price
                                                        ? formatMoney(
                                                              booking.price
                                                                  .final_total,
                                                              booking.price
                                                                  .currency,
                                                          )
                                                        : '—'
                                                }}
                                            </p>
                                            <BookingDailyAverage
                                                v-if="booking.price"
                                                :total="
                                                    booking.price.final_total
                                                "
                                                :days="booking.total_days"
                                                :currency="
                                                    booking.price.currency
                                                "
                                                class="mt-2 text-left font-normal"
                                            />
                                        </div>
                                    </div>
                                </Link>
                                <div
                                    v-if="
                                        canManage &&
                                        (booking.status === 'pending' ||
                                            canCancel(booking))
                                    "
                                    class="flex gap-2 px-4 pb-4"
                                >
                                    <Button
                                        v-if="
                                            canManage &&
                                            booking.status === 'pending'
                                        "
                                        type="button"
                                        size="sm"
                                        :disabled="
                                            quickActionId === booking.public_id
                                        "
                                        @click="approveFromList(booking)"
                                    >
                                        <Check />{{ t('Approve') }}
                                    </Button>
                                    <Button
                                        v-if="canManage && canCancel(booking)"
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        class="text-destructive"
                                        @click="openCancel(booking)"
                                    >
                                        <XCircle />{{ t('Cancel') }}
                                    </Button>
                                </div>
                            </article>
                        </template>
                    </template>
                </div>
                <BookingPagination :paginator="bookings" />
            </template>
        </section>
    </div>

    <Dialog v-model:open="cancelOpen">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ t('Cancel booking') }}</DialogTitle>
                <DialogDescription>
                    {{ cancelTarget?.customer.name }} ·
                    {{ cancelTarget?.vehicle.name }}
                </DialogDescription>
            </DialogHeader>
            <form class="space-y-4" @submit.prevent="cancelFromList">
                <div>
                    <Label for="list_cancel_reason">{{ t('Reason') }}</Label>
                    <textarea
                        id="list_cancel_reason"
                        v-model="cancelForm.reason"
                        class="admin-textarea mt-2"
                        rows="4"
                        required
                    />
                    <InputError
                        class="mt-1"
                        :message="
                            cancelForm.errors.reason ||
                            formError(cancelForm.errors, 'action')
                        "
                    />
                </div>
                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        @click="cancelOpen = false"
                        >{{ t('Keep booking') }}</Button
                    >
                    <Button
                        type="submit"
                        variant="destructive"
                        :disabled="cancelForm.processing"
                    >
                        <XCircle />{{ t('Cancel booking') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
