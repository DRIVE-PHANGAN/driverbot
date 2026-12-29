<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useLocale } from '@/composables/useLocale';
import { shortBookingId } from '@/lib/bookings';

type CalendarDay = {
    date: string;
    state: 'this' | 'busy' | 'request' | 'conflict' | 'free';
    booking: string | null;
};

/** Which days this vehicle is free or taken around the booking. */
const props = defineProps<{
    calendar: { from: string; to: string; days: CalendarDay[] } | null;
}>();
const { t, locale } = useLocale();

const months = computed(() => {
    const groups: {
        key: string;
        title: string;
        blanks: number;
        days: CalendarDay[];
    }[] = [];

    for (const day of props.calendar?.days ?? []) {
        const key = day.date.slice(0, 7);
        let group = groups.find((item) => item.key === key);

        if (!group) {
            const first = new Date(`${key}-01T00:00:00Z`);
            group = {
                key,
                title: new Intl.DateTimeFormat(
                    locale.value === 'ru' ? 'ru-RU' : 'en-US',
                    { month: 'long', year: 'numeric', timeZone: 'UTC' },
                ).format(first),
                // Monday-first grid.
                blanks: (first.getUTCDay() + 6) % 7,
                days: [],
            };
            groups.push(group);
        }

        group.days.push(day);
    }

    return groups;
});

const weekdays = computed(() =>
    locale.value === 'ru'
        ? ['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс']
        : ['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'],
);

const cellClass: Record<CalendarDay['state'], string> = {
    this: 'bg-orange-500 text-white font-semibold',
    busy: 'bg-red-500/80 text-white',
    conflict:
        'bg-[repeating-linear-gradient(45deg,#ef4444_0_4px,#f97316_4px_8px)] text-white font-semibold',
    request: 'border border-dashed border-amber-500 text-amber-600',
    free: 'bg-emerald-500/15 text-foreground',
};

const legend = computed(() => [
    { state: 'this' as const, label: t('This booking') },
    { state: 'busy' as const, label: t('Taken') },
    { state: 'request' as const, label: t('Request') },
    { state: 'free' as const, label: t('Free') },
]);

function title(day: CalendarDay): string {
    return day.booking
        ? `${day.date} · #${shortBookingId(day.booking)}`
        : day.date;
}
</script>

<template>
    <section
        v-if="calendar && calendar.days.length"
        class="min-w-0 rounded-xl border p-4"
        data-booking-vehicle-calendar
    >
        <h3 class="text-sm font-semibold">{{ t('Bike availability') }}</h3>
        <ul class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs">
            <li
                v-for="item in legend"
                :key="item.state"
                class="flex items-center gap-1.5"
            >
                <span
                    class="inline-block size-3 rounded-sm"
                    :class="cellClass[item.state]"
                />{{ item.label }}
            </li>
        </ul>
        <div
            class="mt-3 flex snap-x snap-mandatory gap-4 overflow-x-auto pb-1 sm:grid sm:grid-cols-2 sm:overflow-visible xl:grid-cols-3"
        >
            <div
                v-for="month in months"
                :key="month.key"
                class="w-[260px] shrink-0 snap-start sm:w-auto"
            >
                <p class="mb-1 text-xs font-medium capitalize">
                    {{ month.title }}
                </p>
                <div
                    class="grid grid-cols-7 gap-1 text-center text-[11px] tabular-nums"
                >
                    <span
                        v-for="weekday in weekdays"
                        :key="weekday"
                        class="text-muted-foreground"
                        >{{ weekday }}</span
                    >
                    <span v-for="n in month.blanks" :key="`b${n}`" />
                    <template v-for="day in month.days" :key="day.date">
                        <Link
                            v-if="day.booking && day.state !== 'this'"
                            :href="`/bookings/${day.booking}`"
                            class="rounded py-1"
                            :class="cellClass[day.state]"
                            :title="title(day)"
                            :data-day-state="day.state"
                            >{{ Number(day.date.slice(8)) }}</Link
                        >
                        <span
                            v-else
                            class="rounded py-1"
                            :class="cellClass[day.state]"
                            :title="title(day)"
                            :data-day-state="day.state"
                            >{{ Number(day.date.slice(8)) }}</span
                        >
                    </template>
                </div>
            </div>
        </div>
    </section>
</template>
