<script setup lang="ts">
import { computed } from 'vue';
import { getActiveLocale, useLocale } from '@/composables/useLocale';
import type { AdminStyle } from '@/lib/adminStyles';
import { timelineColorStyle } from '@/lib/timeline';
import {
    timelineHistoryColor,
    vehicleRowColor,
} from '@/lib/timelinePresentation';
import type { TimelineOccupancyStatus } from '@/types';

// A small, static timeline drawn with the live settings of Design & colors:
// the page's design style, the chosen timeline font (--admin-timeline-font)
// and the palette being edited, saved or not.
const props = defineProps<{
    colors: Record<TimelineOccupancyStatus, string>;
    designStyle: AdminStyle;
    paletteLabel: string;
}>();

const { t } = useLocale();

// Widths in % of the preview, so it fills the column it is given.
const NAME = 26;
const DAY = (100 - NAME) / 9;
const ROW = 46;
const TODAY = 1;

// 27 Dec 2026 (a Sunday) to 4 Jan 2027: a month change and two weekends.
const days = computed(() => {
    const locale = getActiveLocale() === 'ru' ? 'ru-RU' : 'en-GB';
    const weekday = new Intl.DateTimeFormat(locale, {
        weekday: 'short',
        timeZone: 'UTC',
    });

    return Array.from({ length: 9 }, (_, index) => {
        const date = new Date(Date.UTC(2026, 11, 27 + index));
        const day = date.getUTCDay();

        return {
            key: index,
            day: date.getUTCDate(),
            weekday: weekday.format(date).slice(0, 2),
            weekend: day === 0 || day === 6,
            monthStart: date.getUTCDate() === 1,
        };
    });
});

const months = computed(() => {
    const locale = getActiveLocale() === 'ru' ? 'ru-RU' : 'en-GB';
    const month = new Intl.DateTimeFormat(locale, {
        month: 'long',
        timeZone: 'UTC',
    });

    return [
        { key: 'dec', label: month.format(Date.UTC(2026, 11, 1)), span: 5 },
        { key: 'jan', label: month.format(Date.UTC(2027, 0, 1)), span: 4 },
    ];
});

type Bar = {
    id: string;
    status: TimelineOccupancyStatus;
    label: string;
    start: number;
    span: number;
    dashed?: boolean;
};

const rows: { id: number; name: string; flag?: string; bars: Bar[] }[] = [
    {
        id: 1,
        name: 'Honda Click 160',
        bars: [
            { id: 'a', status: 'pending', label: 'Pending', start: 0, span: 3 },
            {
                id: 'b',
                status: 'approved',
                label: 'Approved',
                start: 4,
                span: 5,
            },
        ],
    },
    {
        id: 3,
        name: 'Honda PCX 160',
        flag: 'INT',
        bars: [
            {
                id: 'c',
                status: 'active',
                label: 'Active rental',
                start: 0,
                span: 6,
            },
        ],
    },
    {
        id: 6,
        name: 'Yamaha NMAX 155',
        bars: [
            {
                id: 'booking-11',
                status: 'completed',
                label: 'Completed',
                start: 0,
                span: 4,
                dashed: true,
            },
            {
                id: 'booking-12',
                status: 'completed',
                label: 'Completed',
                start: 4,
                span: 5,
                dashed: true,
            },
        ],
    },
    {
        id: 9,
        name: 'Honda Scoopy',
        bars: [
            {
                id: 'd',
                status: 'maintenance',
                label: 'Maintenance',
                start: 1,
                span: 3,
            },
            {
                id: 'booking-14',
                status: 'completed',
                label: 'Completed',
                start: 5,
                span: 4,
                dashed: true,
            },
        ],
    },
];

function barStyle(bar: Bar) {
    const base = props.colors[bar.status];
    // Same rule as the timeline: dark styles tint each finished booking.
    const color =
        props.designStyle !== 'classic' && bar.status === 'completed'
            ? timelineHistoryColor(base, bar.id)
            : base;

    return {
        ...timelineColorStyle(color),
        '--admin-glow': color,
        left: `calc(${NAME + bar.start * DAY}% + 3px)`,
        width: `calc(${bar.span * DAY}% - 6px)`,
        borderStyle: bar.dashed ? 'dashed' : 'solid',
    };
}
</script>

<template>
    <section
        class="space-y-3 rounded-xl border p-4"
        data-timeline-preview
        :aria-label="t('Timeline preview')"
    >
        <div class="flex items-baseline justify-between gap-3">
            <h3 class="text-sm font-medium">{{ t('Timeline preview') }}</h3>
            <span class="text-xs text-muted-foreground">
                {{ t('Palette') }}: {{ t(paletteLabel) }}
            </span>
        </div>

        <div class="overflow-x-auto rounded-lg border">
            <div
                class="timeline-preview-grid relative bg-background text-xs"
                style="min-width: 400px"
            >
                <!-- Months -->
                <div class="flex" :style="{ paddingLeft: `${NAME}%` }">
                    <div
                        v-for="(month, index) in months"
                        :key="month.key"
                        class="timeline-month timeline-preview-month flex h-7 items-center border-r border-b px-3 tracking-widest uppercase"
                        :class="{ 'timeline-preview-month-start': index > 0 }"
                        :style="{ width: `${(month.span / 9) * 100}%` }"
                    >
                        {{ month.label }}
                    </div>
                </div>

                <!-- Days -->
                <div class="flex border-b">
                    <div
                        class="shrink-0 border-r px-2 py-1 text-[11px] text-muted-foreground"
                        :style="{ width: `${NAME}%` }"
                    >
                        {{ t('Vehicle') }}
                    </div>
                    <div
                        v-for="(day, index) in days"
                        :key="day.key"
                        class="timeline-date-head flex shrink-0 flex-col items-center justify-center border-r py-1 tabular-nums"
                        :class="[
                            day.weekend ? 'timeline-preview-weekend' : '',
                            day.monthStart
                                ? 'timeline-preview-month-start'
                                : '',
                            index === TODAY
                                ? 'bg-cyan-50 text-cyan-900 dark:bg-cyan-950 dark:text-cyan-100'
                                : '',
                        ]"
                        :style="{ width: `${DAY}%` }"
                    >
                        <strong>{{ day.day }}</strong>
                        <span class="text-[10px] uppercase opacity-70">{{
                            day.weekday
                        }}</span>
                    </div>
                </div>

                <!-- Vehicle rows -->
                <div
                    v-for="row in rows"
                    :key="row.id"
                    class="relative flex border-b last:border-b-0"
                    :style="{
                        height: `${ROW}px`,
                        '--bike-color': vehicleRowColor(row.id),
                    }"
                >
                    <div
                        class="timeline-preview-label flex shrink-0 items-center gap-1 border-r px-2"
                        :style="{ width: `${NAME}%` }"
                    >
                        <span
                            class="timeline-preview-name min-w-0 flex-1 truncate"
                            >{{ row.name }}</span
                        >
                        <span
                            v-if="row.flag"
                            class="shrink-0 rounded border px-1 py-0.5 text-[9px] leading-none text-muted-foreground"
                            >{{ t(row.flag) }}</span
                        >
                    </div>
                    <div
                        v-for="(day, index) in days"
                        :key="day.key"
                        class="timeline-preview-cell shrink-0 border-r"
                        :class="[
                            day.weekend ? 'timeline-preview-weekend' : '',
                            day.monthStart
                                ? 'timeline-preview-month-start'
                                : '',
                            index === TODAY
                                ? 'bg-cyan-50/50 dark:bg-cyan-950/30'
                                : '',
                        ]"
                        :style="{ width: `${DAY}%` }"
                    />
                    <div
                        v-for="bar in row.bars"
                        :key="bar.id"
                        class="timeline-occupancy absolute top-1/2 flex h-6 -translate-y-1/2 items-center truncate rounded-md border px-2 text-[11px]"
                        :style="barStyle(bar)"
                    >
                        {{ t(bar.label) }}
                    </div>
                </div>
            </div>
        </div>

        <p class="text-xs text-muted-foreground">
            {{
                t(
                    'Changes show here at once. Colors apply to the timeline after saving; style and fonts right away.',
                )
            }}
        </p>
    </section>
</template>

<style scoped>
.timeline-preview-grid,
.timeline-preview-grid * {
    font-family:
        var(--admin-timeline-font, 'Rajdhani'), ui-sans-serif, system-ui,
        sans-serif;
    font-weight: 700;
}
.timeline-preview-month {
    background: color-mix(in srgb, #55c5a8 10%, var(--background));
}
.timeline-preview-label {
    background: color-mix(in srgb, var(--bike-color) 24%, var(--background));
}
.timeline-preview-cell {
    background: color-mix(in srgb, var(--bike-color) 16%, var(--background));
}
.timeline-preview-name {
    padding: 2px 6px;
    border: 1px solid color-mix(in srgb, var(--bike-color) 48%, #777e7b);
    border-radius: 5px;
    background: #111;
    color: #fff;
}
.timeline-preview-weekend {
    background-image: linear-gradient(
        color-mix(in srgb, #3988ff 12%, transparent),
        color-mix(in srgb, #ec4899 10%, transparent)
    );
    filter: brightness(0.86);
}
.timeline-preview-month-start {
    border-left: 2px solid
        color-mix(in srgb, var(--admin-accent, #55c5a8) 75%, transparent);
}
</style>

<style>
/* The layout <main> clips overflow-x, which makes it a scroll container that
   never scrolls and traps position: sticky. Clip without scrolling instead,
   so the preview stays in view (same fix as the timeline page). */
main:has([data-timeline-preview]) {
    overflow-x: clip;
    overflow-y: visible;
}
</style>
