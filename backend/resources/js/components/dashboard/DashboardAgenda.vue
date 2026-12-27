<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import {
    ArrowDownLeft,
    ArrowUpRight,
    Bike,
    Car,
    Check,
    KeyRound,
    MapPin,
    Phone,
    Undo2,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import BookingStatusBadge from '@/components/bookings/BookingStatusBadge.vue';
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
import {
    daysFromToday,
    formatWeekdayDate,
    relativeDayKey,
    shortBookingId,
} from '@/lib/bookings';
import type { BookingListItem } from '@/types';

type Period = 1 | 2 | 3 | 7;
type TypeFilter = '' | 'scooter' | 'car';
type QuickAction = 'approve' | 'activate' | 'complete';

const props = defineProps<{
    agenda: BookingListItem[];
    today: string;
    canManage: boolean;
}>();

const { t } = useLocale();
const STORAGE_KEY = 'dashboard_agenda_controls';

function storedControls(): {
    period: Period;
    type: TypeFilter;
    delivery: boolean;
} {
    const fallback = {
        period: 2 as Period,
        type: '' as TypeFilter,
        delivery: false,
    };

    if (typeof window === 'undefined') {
        return fallback;
    }

    try {
        const stored = JSON.parse(localStorage.getItem(STORAGE_KEY) ?? '{}');

        return {
            period: [1, 2, 3, 7].includes(stored.period)
                ? stored.period
                : fallback.period,
            type: ['', 'scooter', 'car'].includes(stored.type)
                ? stored.type
                : fallback.type,
            delivery: stored.delivery === true,
        };
    } catch {
        return fallback;
    }
}

const initial = storedControls();
const period = ref<Period>(initial.period);
const typeFilter = ref<TypeFilter>(initial.type);
const deliveryOnly = ref(initial.delivery);

watch([period, typeFilter, deliveryOnly], () => {
    localStorage.setItem(
        STORAGE_KEY,
        JSON.stringify({
            period: period.value,
            type: typeFilter.value,
            delivery: deliveryOnly.value,
        }),
    );
});

const periods: Array<{ value: Period; label: string }> = [
    { value: 1, label: 'Today' },
    { value: 2, label: 'Today + tomorrow' },
    { value: 3, label: '3 days' },
    { value: 7, label: 'Week' },
];

const typeOptions: Array<{ value: TypeFilter; label: string }> = [
    { value: '', label: 'All' },
    { value: 'scooter', label: 'Scooters' },
    { value: 'car', label: 'Cars' },
];

const visible = computed(() =>
    props.agenda.filter((booking) => {
        const event = booking.next_event;

        if (!event) {
            return false;
        }

        const offset = daysFromToday(event.date, props.today);

        return (
            offset >= 0 &&
            offset < period.value &&
            (typeFilter.value === '' ||
                booking.vehicle.type === typeFilter.value) &&
            (!deliveryOnly.value || event.delivery_required)
        );
    }),
);

type DayGroup = { date: string; items: BookingListItem[] };

function byDay(items: BookingListItem[]): DayGroup[] {
    const groups: DayGroup[] = [];

    for (const booking of items) {
        const date = booking.next_event!.date;
        const last = groups[groups.length - 1];

        if (last && last.date === date) {
            last.items.push(booking);
        } else {
            groups.push({ date, items: [booking] });
        }
    }

    return groups;
}

const columns = computed(() => [
    {
        key: 'pickup',
        title: 'Pickups',
        icon: ArrowUpRight,
        tone: 'text-violet-600',
        days: byDay(
            visible.value.filter((b) => b.next_event?.type === 'pickup'),
        ),
        count: visible.value.filter((b) => b.next_event?.type === 'pickup')
            .length,
        empty: 'No pickups in this period.',
    },
    {
        key: 'return',
        title: 'Returns',
        icon: ArrowDownLeft,
        tone: 'text-cyan-600',
        days: byDay(
            visible.value.filter((b) => b.next_event?.type === 'return'),
        ),
        count: visible.value.filter((b) => b.next_event?.type === 'return')
            .length,
        empty: 'No returns in this period.',
    },
]);

function dayTitle(date: string): string {
    const key = relativeDayKey(date, props.today);

    return key
        ? `${t(key)} · ${formatWeekdayDate(date)}`
        : formatWeekdayDate(date);
}

function actionFor(booking: BookingListItem): QuickAction | null {
    if (!props.canManage) {
        return null;
    }

    if (booking.status === 'pending') {
        return 'approve';
    }

    if (booking.status === 'approved') {
        return 'activate';
    }

    if (booking.status === 'active') {
        return 'complete';
    }

    return null;
}

const actionLabels: Record<QuickAction, string> = {
    approve: 'Approve',
    activate: 'Hand over',
    complete: 'Take back',
};

const actionQuestions: Record<QuickAction, string> = {
    approve: 'Approve this booking?',
    activate: 'Hand over the vehicle and start the rental?',
    complete: 'Take the vehicle back and complete the rental?',
};

const confirmTarget = ref<{
    booking: BookingListItem;
    action: QuickAction;
} | null>(null);
const processing = ref(false);
const actionError = ref('');
const confirmOpen = computed({
    get: () => confirmTarget.value !== null,
    set: (open: boolean) => {
        if (!open && !processing.value) {
            confirmTarget.value = null;
            actionError.value = '';
        }
    },
});

function askAction(booking: BookingListItem, action: QuickAction): void {
    actionError.value = '';
    confirmTarget.value = { booking, action };
}

function runAction(): void {
    if (!confirmTarget.value) {
        return;
    }

    const { booking, action } = confirmTarget.value;
    const query = new URLSearchParams({ return_to: '/dashboard' });
    processing.value = true;

    router.post(
        `/bookings/${booking.public_id}/${action}?${query}`,
        {},
        {
            preserveScroll: true,
            onSuccess: () => {
                processing.value = false;
                confirmOpen.value = false;
            },
            onError: (errors) => {
                actionError.value = t(
                    Object.values(errors)[0] ?? 'Booking could not be updated.',
                );
            },
            onFinish: () => (processing.value = false),
        },
    );
}
</script>

<template>
    <section
        class="min-w-0 border-b px-4 py-6 sm:px-6 lg:px-8"
        aria-labelledby="agenda-heading"
        data-dashboard-agenda
    >
        <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h2 id="agenda-heading" class="font-semibold">
                    {{ t('Pickups and returns') }}
                </h2>
                <p class="mt-1 text-sm text-muted-foreground">
                    {{ t('Who to hand a vehicle to and whom to meet.') }}
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <div
                    class="inline-flex rounded-md border bg-muted/30 p-0.5"
                    role="group"
                    :aria-label="t('Period')"
                >
                    <button
                        v-for="option in periods"
                        :key="option.value"
                        type="button"
                        class="h-8 rounded px-3 text-sm font-medium transition-colors duration-350 motion-reduce:transition-none"
                        :aria-pressed="period === option.value"
                        :class="
                            period === option.value
                                ? 'bg-background shadow-xs'
                                : 'text-muted-foreground hover:text-foreground'
                        "
                        @click="period = option.value"
                    >
                        {{ t(option.label) }}
                    </button>
                </div>
                <div
                    class="inline-flex rounded-md border bg-muted/30 p-0.5"
                    role="group"
                    :aria-label="t('Vehicle type')"
                >
                    <button
                        v-for="option in typeOptions"
                        :key="option.value"
                        type="button"
                        class="h-8 rounded px-3 text-sm font-medium transition-colors duration-350 motion-reduce:transition-none"
                        :aria-pressed="typeFilter === option.value"
                        :class="
                            typeFilter === option.value
                                ? 'bg-background shadow-xs'
                                : 'text-muted-foreground hover:text-foreground'
                        "
                        @click="typeFilter = option.value"
                    >
                        {{ t(option.label) }}
                    </button>
                </div>
                <button
                    type="button"
                    class="inline-flex h-9 items-center gap-1.5 rounded-md border px-3 text-sm font-medium transition-colors duration-350 motion-reduce:transition-none"
                    :aria-pressed="deliveryOnly"
                    :class="
                        deliveryOnly
                            ? 'border-amber-500/60 bg-amber-500/10 text-amber-700 dark:text-amber-300'
                            : 'text-muted-foreground hover:text-foreground'
                    "
                    @click="deliveryOnly = !deliveryOnly"
                >
                    <MapPin class="size-4" />
                    {{ t('Delivery only') }}
                </button>
            </div>
        </div>

        <div class="grid gap-4 lg:grid-cols-2">
            <div
                v-for="column in columns"
                :key="column.key"
                class="min-w-0 rounded-md border"
                :data-agenda-column="column.key"
            >
                <div
                    class="flex items-center justify-between gap-2 border-b bg-muted/35 px-4 py-2.5"
                >
                    <p class="flex items-center gap-2 text-sm font-semibold">
                        <component
                            :is="column.icon"
                            class="size-4"
                            :class="column.tone"
                        />
                        {{ t(column.title) }}
                    </p>
                    <span
                        class="rounded-full bg-background px-2 py-0.5 text-xs font-semibold tabular-nums"
                        >{{ column.count }}</span
                    >
                </div>

                <p
                    v-if="column.days.length === 0"
                    class="px-4 py-8 text-center text-sm text-muted-foreground"
                >
                    {{ t(column.empty) }}
                </p>

                <div v-for="day in column.days" :key="day.date">
                    <p
                        class="border-b bg-muted/15 px-4 py-1.5 text-xs font-medium text-muted-foreground capitalize"
                    >
                        {{ dayTitle(day.date) }}
                        <span class="tabular-nums"
                            >· {{ day.items.length }}</span
                        >
                    </p>
                    <div class="divide-y border-b last:border-b-0">
                        <div
                            v-for="booking in day.items"
                            :key="booking.public_id"
                            class="grid grid-cols-[3.25rem_5.25rem_minmax(0,1fr)] items-center gap-3 px-4 py-2.5 hover:bg-muted/25"
                            data-agenda-row
                        >
                            <p
                                class="text-sm font-semibold tabular-nums"
                                :class="
                                    booking.next_event?.late
                                        ? 'text-rose-600'
                                        : ''
                                "
                            >
                                {{ booking.next_event?.time ?? '—' }}
                            </p>
                            <Link
                                :href="`/bookings/${booking.public_id}`"
                                class="relative grid h-14 w-21 place-items-center overflow-hidden rounded-md border border-transparent bg-black"
                                :class="{
                                    'vehicle-icon-glow vehicle-icon-glow--grow-right':
                                        booking.vehicle.icon_url,
                                }"
                                tabindex="-1"
                                aria-hidden="true"
                            >
                                <img
                                    v-if="booking.vehicle.icon_url"
                                    :src="booking.vehicle.icon_url"
                                    alt=""
                                    loading="lazy"
                                    width="84"
                                    height="56"
                                    class="h-14 w-21 object-contain"
                                />
                                <component
                                    :is="
                                        booking.vehicle.type === 'car'
                                            ? Car
                                            : Bike
                                    "
                                    v-else
                                    class="size-5 text-muted-foreground"
                                />
                            </Link>
                            <div
                                class="flex min-w-0 flex-wrap items-center justify-between gap-x-3 gap-y-1.5"
                            >
                                <div class="min-w-0">
                                    <Link
                                        :href="`/bookings/${booking.public_id}`"
                                        class="block truncate font-medium hover:underline"
                                    >
                                        {{ booking.customer.name }}
                                    </Link>
                                    <p
                                        class="truncate text-xs text-muted-foreground"
                                    >
                                        {{ booking.vehicle.name }} · #{{
                                            shortBookingId(booking.public_id)
                                        }}
                                    </p>
                                    <p
                                        v-if="
                                            booking.next_event
                                                ?.delivery_required
                                        "
                                        class="mt-0.5 flex items-center gap-1 truncate text-xs text-amber-700 dark:text-amber-300"
                                        :title="
                                            booking.next_event
                                                .delivery_address ?? ''
                                        "
                                    >
                                        <MapPin class="size-3 shrink-0" />
                                        {{ t('Delivery')
                                        }}<span
                                            v-if="
                                                booking.next_event
                                                    .delivery_address
                                            "
                                            class="truncate"
                                            >:
                                            {{
                                                booking.next_event
                                                    .delivery_address
                                            }}</span
                                        >
                                    </p>
                                </div>
                                <div class="flex items-center gap-1.5">
                                    <span
                                        v-if="booking.next_event?.late"
                                        class="rounded-full bg-rose-500/10 px-2 py-0.5 text-xs font-medium text-rose-700 dark:text-rose-300"
                                        >{{ t('Late') }}</span
                                    >
                                    <BookingStatusBadge
                                        v-if="booking.status === 'pending'"
                                        :status="booking.status"
                                    />
                                    <Button
                                        v-if="booking.customer.phone"
                                        as-child
                                        variant="ghost"
                                        size="icon-sm"
                                        :title="booking.customer.phone"
                                    >
                                        <a
                                            :href="`tel:${booking.customer.phone}`"
                                            ><Phone /><span class="sr-only">{{
                                                booking.customer.phone
                                            }}</span></a
                                        >
                                    </Button>
                                    <Button
                                        v-if="actionFor(booking)"
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        :data-agenda-action="actionFor(booking)"
                                        @click="
                                            askAction(
                                                booking,
                                                actionFor(booking)!,
                                            )
                                        "
                                    >
                                        <Check
                                            v-if="
                                                actionFor(booking) === 'approve'
                                            "
                                        />
                                        <KeyRound
                                            v-else-if="
                                                actionFor(booking) ===
                                                'activate'
                                            "
                                        />
                                        <Undo2 v-else />
                                        {{
                                            t(actionLabels[actionFor(booking)!])
                                        }}
                                    </Button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <Dialog v-model:open="confirmOpen">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{
                    confirmTarget
                        ? t(actionQuestions[confirmTarget.action])
                        : ''
                }}</DialogTitle>
                <DialogDescription>
                    {{ confirmTarget?.booking.customer.name }} ·
                    {{ confirmTarget?.booking.vehicle.name }}
                </DialogDescription>
            </DialogHeader>
            <p v-if="actionError" class="text-sm text-destructive">
                {{ actionError }}
            </p>
            <DialogFooter>
                <Button
                    type="button"
                    variant="outline"
                    @click="confirmOpen = false"
                    >{{ t('Cancel') }}</Button
                >
                <Button
                    type="button"
                    :disabled="processing"
                    data-agenda-confirm
                    @click="runAction"
                >
                    {{
                        confirmTarget
                            ? t(actionLabels[confirmTarget.action])
                            : ''
                    }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
