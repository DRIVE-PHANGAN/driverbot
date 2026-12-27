<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    AlarmClock,
    BadgeDollarSign,
    CheckCircle2,
    FileWarning,
    Hourglass,
    TimerOff,
} from '@lucide/vue';
import type { Component } from 'vue';
import { computed } from 'vue';
import { useLocale } from '@/composables/useLocale';
import {
    formatWeekdayDate,
    relativeDayKey,
    shortBookingId,
} from '@/lib/bookings';
import type { BookingNextEvent, BookingStatus } from '@/types';

export type AttentionItem = {
    public_id: string;
    status: BookingStatus;
    customer: string;
    vehicle: string;
    vehicle_type: string;
    starts_on: string | null;
    ends_on: string | null;
    next_event: BookingNextEvent | null;
    waiting_minutes: number | null;
};

export type AttentionGroup = { count: number; items: AttentionItem[] };

export type DashboardAttentionData = {
    overdue_returns: AttentionGroup;
    overdue_pickups: AttentionGroup;
    requests: AttentionGroup;
    no_documents: AttentionGroup;
    no_price: AttentionGroup;
};

const props = defineProps<{
    attention: DashboardAttentionData;
    today: string;
    slowRequestMinutes: number;
}>();

const { t } = useLocale();

type GroupKey = keyof DashboardAttentionData;

const definitions: Array<{
    key: GroupKey;
    title: string;
    icon: Component;
    tone: string;
    href: string;
}> = [
    {
        key: 'overdue_returns',
        title: 'Overdue returns',
        icon: TimerOff,
        tone: 'text-rose-600',
        href: '/bookings?scope=overdue&event=return',
    },
    {
        key: 'overdue_pickups',
        title: 'Pickups not started',
        icon: AlarmClock,
        tone: 'text-rose-600',
        href: '/bookings?scope=overdue&event=pickup',
    },
    {
        key: 'requests',
        title: 'Requests waiting for an answer',
        icon: Hourglass,
        tone: 'text-amber-600',
        href: '/bookings?scope=requests',
    },
    {
        key: 'no_documents',
        title: 'Pickups soon without documents',
        icon: FileWarning,
        tone: 'text-amber-600',
        href: '/bookings?scope=week&event=pickup&documents=no',
    },
    {
        key: 'no_price',
        title: 'Bookings without a price',
        icon: BadgeDollarSign,
        tone: 'text-amber-600',
        href: '/bookings?scope=active',
    },
];

const groups = computed(() =>
    definitions
        .map((definition) => ({
            ...definition,
            ...props.attention[definition.key],
        }))
        .filter((group) => group.count > 0),
);

function waiting(minutes: number): string {
    if (minutes < 60) {
        return t(':count min', { count: minutes });
    }

    if (minutes < 60 * 24) {
        return t(':count h', { count: Math.floor(minutes / 60) });
    }

    return t(':count d', { count: Math.floor(minutes / (60 * 24)) });
}

function eventText(item: AttentionItem): string {
    const event = item.next_event;

    if (!event) {
        return item.starts_on ? formatWeekdayDate(item.starts_on) : '';
    }

    const key = relativeDayKey(event.date, props.today);
    const day = key ? t(key) : formatWeekdayDate(event.date);

    return event.time ? `${day}, ${event.time}` : day;
}

function detail(group: GroupKey, item: AttentionItem): string {
    if (group === 'requests' && item.waiting_minutes !== null) {
        return t('Waiting :time', { time: waiting(item.waiting_minutes) });
    }

    return eventText(item);
}

function isUrgent(group: GroupKey, item: AttentionItem): boolean {
    return (
        group === 'requests' &&
        item.waiting_minutes !== null &&
        item.waiting_minutes >= props.slowRequestMinutes
    );
}
</script>

<template>
    <section
        class="border-b px-4 py-6 sm:px-6 lg:px-8"
        aria-labelledby="attention-heading"
        data-dashboard-attention
    >
        <div class="mb-4 flex items-center gap-2">
            <h2 id="attention-heading" class="font-semibold">
                {{ t('Needs attention') }}
            </h2>
            <span
                v-if="groups.length"
                class="rounded-full bg-rose-500/10 px-2 py-0.5 text-xs font-semibold text-rose-700 tabular-nums dark:text-rose-300"
                >{{ groups.reduce((sum, group) => sum + group.count, 0) }}</span
            >
        </div>

        <p
            v-if="groups.length === 0"
            class="flex items-center gap-2 rounded-md border border-dashed px-4 py-4 text-sm text-muted-foreground"
        >
            <CheckCircle2 class="size-4 text-emerald-600" />
            {{ t('All clear: nothing is late or waiting.') }}
        </p>

        <div v-else class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
            <div
                v-for="group in groups"
                :key="group.key"
                class="min-w-0 rounded-md border"
                :data-attention-group="group.key"
            >
                <Link
                    :href="group.href"
                    class="flex items-center justify-between gap-2 border-b px-4 py-2.5 hover:bg-muted/30"
                >
                    <span class="flex items-center gap-2 text-sm font-semibold">
                        <component
                            :is="group.icon"
                            class="size-4"
                            :class="group.tone"
                        />
                        {{ t(group.title) }}
                    </span>
                    <span
                        class="text-sm font-semibold tabular-nums"
                        :class="group.tone"
                        >{{ group.count }}</span
                    >
                </Link>
                <ul class="divide-y">
                    <li v-for="item in group.items" :key="item.public_id">
                        <Link
                            :href="`/bookings/${item.public_id}`"
                            class="flex items-center justify-between gap-3 px-4 py-2 text-sm hover:bg-muted/25"
                        >
                            <span class="min-w-0">
                                <span class="block truncate font-medium">{{
                                    item.customer
                                }}</span>
                                <span
                                    class="block truncate text-xs text-muted-foreground"
                                    >{{ item.vehicle }} · #{{
                                        shortBookingId(item.public_id)
                                    }}</span
                                >
                            </span>
                            <span
                                class="shrink-0 text-xs tabular-nums"
                                :class="
                                    isUrgent(group.key, item) ||
                                    group.key.startsWith('overdue')
                                        ? 'font-medium text-rose-600'
                                        : 'text-muted-foreground'
                                "
                                >{{ detail(group.key, item) }}</span
                            >
                        </Link>
                    </li>
                    <li
                        v-if="group.count > group.items.length"
                        class="px-4 py-2 text-xs text-muted-foreground"
                    >
                        <Link :href="group.href" class="hover:underline">{{
                            t('And :count more', {
                                count: group.count - group.items.length,
                            })
                        }}</Link>
                    </li>
                </ul>
            </div>
        </div>
    </section>
</template>
