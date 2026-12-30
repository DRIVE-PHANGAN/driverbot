<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import BookingStatusBadge from '@/components/bookings/BookingStatusBadge.vue';
import { useLocale } from '@/composables/useLocale';
import { formatDate, formatDateTime, formatMoney } from '@/lib/bookings';
import type { VehicleBookingRow, VehicleBookings } from '@/types';

/*
 * Bookings of one vehicle: is it free right now, what comes next, and every
 * past rental, each opening its booking.
 */
const props = defineProps<{ bookings: VehicleBookings }>();
const { t } = useLocale();

const filter = ref<'all' | 'completed' | 'cancelled'>('all');
const cancelled = new Set([
    'cancelled',
    'cancelled_by_client',
    'cancelled_unavailable',
    'expired',
    'no_show',
]);
const history = computed(() =>
    props.bookings.history.filter((row) =>
        filter.value === 'all'
            ? true
            : filter.value === 'completed'
              ? row.status === 'completed'
              : cancelled.has(row.status),
    ),
);

function period(row: VehicleBookingRow): string {
    const start = `${formatDate(row.starts_on)}${row.pickup_time ? `, ${row.pickup_time}` : ''}`;
    const end = `${formatDate(row.ends_on)}${row.return_time ? `, ${row.return_time}` : ''}`;

    return `${start} — ${end}`;
}

const nowText = computed(() => {
    const now = props.bookings.now;

    if (now.state === 'rented') {
        return now.until
            ? t('Rented until :moment', { moment: formatDateTime(now.until) })
            : t('Rented');
    }

    if (now.state === 'maintenance') {
        return now.until
            ? t('In maintenance until :moment', {
                  moment: formatDateTime(now.until),
              })
            : t('In maintenance');
    }

    return now.next_starts_at
        ? t('Free now, next rental from :moment', {
              moment: formatDateTime(now.next_starts_at),
          })
        : t('Free now, nothing booked ahead');
});
</script>

<template>
    <div class="border-t">
        <section id="bookings" class="px-4 py-6 sm:px-6 lg:px-8">
            <p class="text-sm text-muted-foreground">{{ t('Rentals') }}</p>
            <h2 class="text-lg font-semibold">{{ t('Bookings') }}</h2>

            <div
                class="mt-4 flex flex-wrap items-center gap-3 rounded-lg border px-4 py-3"
                :class="
                    bookings.now.state === 'free'
                        ? 'border-emerald-300/60 bg-emerald-500/5'
                        : bookings.now.state === 'maintenance'
                          ? 'border-amber-300/60 bg-amber-500/5'
                          : 'border-orange-300/60 bg-orange-500/5'
                "
                data-vehicle-now
            >
                <span
                    class="size-2.5 shrink-0 rounded-full"
                    :class="
                        bookings.now.state === 'free'
                            ? 'bg-emerald-500'
                            : bookings.now.state === 'maintenance'
                              ? 'bg-amber-500'
                              : 'bg-orange-500'
                    "
                />
                <p class="font-medium">{{ nowText }}</p>
                <span
                    v-if="bookings.now.label"
                    class="text-sm text-muted-foreground"
                    >{{ bookings.now.label }}</span
                >
                <Link
                    v-if="bookings.now.booking_public_id"
                    :href="`/bookings/${bookings.now.booking_public_id}`"
                    class="text-sm font-medium underline underline-offset-4"
                    >{{ t('Open booking') }}</Link
                >
            </div>

            <p class="mt-3 text-sm text-muted-foreground">
                {{ t('Completed rentals') }}: {{ bookings.counts.completed }} ·
                {{ t('Rental days') }}: {{ bookings.counts.total_days }} ·
                {{ t('Cancelled') }}: {{ bookings.counts.cancelled }}
            </p>

            <h3 class="mt-6 text-sm font-semibold">
                {{ t('Now and upcoming') }} ({{ bookings.upcoming.length }})
            </h3>
            <p
                v-if="!bookings.upcoming.length"
                class="mt-2 text-sm text-muted-foreground"
            >
                {{ t('No upcoming bookings.') }}
            </p>
            <ul v-else class="mt-2 divide-y rounded-lg border">
                <li v-for="row in bookings.upcoming" :key="row.public_id">
                    <Link
                        :href="`/bookings/${row.public_id}`"
                        class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3 text-sm hover:bg-muted/50"
                        data-vehicle-booking
                    >
                        <BookingStatusBadge :status="row.status" />
                        <span class="font-medium">{{
                            row.customer_name || `#${row.public_id.slice(0, 8)}`
                        }}</span>
                        <span class="text-muted-foreground tabular-nums">{{
                            period(row)
                        }}</span>
                        <span
                            v-if="row.final_total !== null"
                            class="ml-auto tabular-nums"
                            >{{
                                formatMoney(
                                    row.final_total,
                                    row.currency || 'THB',
                                )
                            }}</span
                        >
                    </Link>
                </li>
            </ul>

            <div class="mt-6 flex flex-wrap items-center gap-2">
                <h3 class="text-sm font-semibold">
                    {{ t('History') }} ({{ bookings.history_total }})
                </h3>
                <div class="ml-auto flex gap-1">
                    <button
                        v-for="option in [
                            ['all', 'All'],
                            ['completed', 'Completed'],
                            ['cancelled', 'Cancelled'],
                        ] as const"
                        :key="option[0]"
                        type="button"
                        class="rounded-md border px-3 py-1 text-xs font-medium"
                        :class="
                            filter === option[0]
                                ? 'bg-foreground text-background'
                                : 'hover:bg-muted'
                        "
                        @click="filter = option[0]"
                    >
                        {{ t(option[1]) }}
                    </button>
                </div>
            </div>
            <p
                v-if="!history.length"
                class="mt-2 text-sm text-muted-foreground"
            >
                {{ t('No bookings yet.') }}
            </p>
            <ul v-else class="mt-2 divide-y rounded-lg border">
                <li v-for="row in history" :key="row.public_id">
                    <Link
                        :href="`/bookings/${row.public_id}`"
                        class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3 text-sm hover:bg-muted/50"
                        data-vehicle-booking
                    >
                        <BookingStatusBadge :status="row.status" />
                        <span class="font-medium">{{
                            row.customer_name || `#${row.public_id.slice(0, 8)}`
                        }}</span>
                        <span class="text-muted-foreground tabular-nums">{{
                            period(row)
                        }}</span>
                        <span
                            v-if="row.completed_at"
                            class="text-xs text-muted-foreground"
                            >{{ t('Returned') }}:
                            {{ formatDateTime(row.completed_at) }}</span
                        >
                        <span
                            v-if="row.final_total !== null"
                            class="ml-auto tabular-nums"
                            >{{
                                formatMoney(
                                    row.final_total,
                                    row.currency || 'THB',
                                )
                            }}</span
                        >
                    </Link>
                </li>
            </ul>
            <p
                v-if="bookings.history_total > bookings.history.length"
                class="mt-2 text-xs text-muted-foreground"
            >
                {{
                    t('Showing the latest :count.', {
                        count: bookings.history.length,
                    })
                }}
            </p>
        </section>
    </div>
</template>
