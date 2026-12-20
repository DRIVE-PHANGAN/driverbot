<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useLocale } from '@/composables/useLocale';
import { financeMoney } from '@/lib/finance';
import {
    financeChange,
    financeCompact,
    financeLatestMonth,
    financeMonthName,
} from '@/lib/financeWidgets';
import type { FinanceMonth, FinancePeriod } from '@/lib/financeWidgets';

const props = defineProps<{
    months: FinanceMonth[];
    period: FinancePeriod;
    year: number;
}>();

const { t, locale } = useLocale();
const money = (value: number): string => financeMoney(value, locale.value);

// Range pills, like 1M / 3M / 1Y in the samples.
const ranges = [
    { key: 3, label: '3 months' },
    { key: 6, label: '6 months' },
    { key: 12, label: 'Year' },
] as const;
const range = ref<3 | 6 | 12>(12);

const latest = computed(() => financeLatestMonth(props.period, props.year));
const shown = computed(() => {
    if (range.value === 12) {
        return props.months;
    }

    const end = Math.max(range.value, latest.value);

    return props.months.filter(
        (month) => month.month > end - range.value && month.month <= end,
    );
});
const total = computed(() =>
    shown.value.reduce((sum, month) => sum + month.revenue, 0),
);
const previousTotal = computed(() => {
    if (range.value === 12) {
        return 0;
    }

    const first = shown.value[0]?.month ?? 1;

    return props.months
        .filter(
            (month) =>
                month.month >= first - range.value && month.month < first,
        )
        .reduce((sum, month) => sum + month.revenue, 0);
});
const change = computed(() =>
    range.value === 12 ? null : financeChange(total.value, previousTotal.value),
);

// Drawing box.
const W = 640;
const H = 220;
const PAD = { top: 16, right: 18, bottom: 26, left: 46 };
const plotW = W - PAD.left - PAD.right;
const plotH = H - PAD.top - PAD.bottom;

const scaleMax = computed(() => {
    const max = Math.max(1, ...shown.value.map((month) => month.revenue));
    const magnitude = 10 ** Math.floor(Math.log10(max));

    return Math.ceil((max * 1.1) / magnitude) * magnitude;
});
const points = computed(() => {
    const count = shown.value.length;

    return shown.value.map((month, index) => ({
        ...month,
        x: PAD.left + (count > 1 ? (index / (count - 1)) * plotW : plotW / 2),
        y: PAD.top + plotH - (month.revenue / scaleMax.value) * plotH,
    }));
});

// A smooth line through the points (Catmull-Rom turned into Bézier curves).
const linePath = computed(() => {
    const list = points.value;

    if (list.length === 0) {
        return '';
    }

    let path = `M${list[0].x},${list[0].y}`;

    for (let i = 0; i < list.length - 1; i++) {
        const p0 = list[Math.max(0, i - 1)];
        const p1 = list[i];
        const p2 = list[i + 1];
        const p3 = list[Math.min(list.length - 1, i + 2)];
        const c1x = p1.x + (p2.x - p0.x) / 6;
        const c1y = Math.min(PAD.top + plotH, p1.y + (p2.y - p0.y) / 6);
        const c2x = p2.x - (p3.x - p1.x) / 6;
        const c2y = Math.min(PAD.top + plotH, p2.y - (p3.y - p1.y) / 6);
        path += ` C${c1x},${c1y} ${c2x},${c2y} ${p2.x},${p2.y}`;
    }

    return path;
});
const areaPath = computed(() => {
    const list = points.value;

    if (list.length === 0) {
        return '';
    }

    const bottom = PAD.top + plotH;

    return `${linePath.value} L${list[list.length - 1].x},${bottom} L${list[0].x},${bottom} Z`;
});
const ticks = computed(() =>
    [0, 0.25, 0.5, 0.75, 1].map((share) => ({
        y: PAD.top + plotH - share * plotH,
        label: financeCompact(scaleMax.value * share, locale.value),
    })),
);

// The highlighted month: the one under the pointer, otherwise the latest one.
const hovered = ref<number | null>(null);
const active = computed(() => {
    const list = points.value;

    if (list.length === 0) {
        return null;
    }

    if (hovered.value !== null) {
        return list[hovered.value] ?? null;
    }

    return (
        list.find((point) => point.month === latest.value) ??
        list[list.length - 1]
    );
});
watch(range, () => (hovered.value = null));

function onMove(event: PointerEvent): void {
    const svg = event.currentTarget as SVGSVGElement;
    const box = svg.getBoundingClientRect();
    const x = ((event.clientX - box.left) / box.width) * W;
    let best = 0;

    points.value.forEach((point, index) => {
        if (Math.abs(point.x - x) < Math.abs(points.value[best].x - x)) {
            best = index;
        }
    });
    hovered.value = best;
}
</script>

<template>
    <section class="fin-card fin-trend" data-finance-trend>
        <header class="fin-trend-head">
            <div>
                <h2>{{ t('Income dynamics') }}</h2>
                <div class="fin-trend-total">
                    <strong>{{ money(total) }}</strong>
                    <span
                        v-if="change !== null"
                        class="fin-chip"
                        :data-trend="change >= 0 ? 'up' : 'down'"
                        >{{ change >= 0 ? '▲' : '▼' }}
                        {{ Math.abs(change).toFixed(1) }}%</span
                    >
                    <small v-if="change !== null">{{
                        t('to the previous period')
                    }}</small>
                    <small v-else>{{ year }}</small>
                </div>
            </div>
            <div class="fin-pills" role="radiogroup" :aria-label="t('Period')">
                <button
                    v-for="option in ranges"
                    :key="option.key"
                    type="button"
                    role="radio"
                    :aria-checked="range === option.key"
                    @click="range = option.key"
                >
                    {{ t(option.label) }}
                </button>
            </div>
        </header>

        <div class="fin-trend-plot">
            <svg
                :viewBox="`0 0 ${W} ${H}`"
                role="img"
                :aria-label="t('Income dynamics')"
                @pointermove="onMove"
                @pointerleave="hovered = null"
            >
                <defs>
                    <linearGradient
                        id="fin-trend-fill"
                        x1="0"
                        y1="0"
                        x2="0"
                        y2="1"
                    >
                        <stop offset="0%" class="fin-trend-stop-top" />
                        <stop offset="100%" class="fin-trend-stop-bottom" />
                    </linearGradient>
                </defs>
                <g class="fin-trend-grid">
                    <template v-for="tick in ticks" :key="tick.y">
                        <line
                            :x1="PAD.left"
                            :x2="W - PAD.right"
                            :y1="tick.y"
                            :y2="tick.y"
                        />
                        <text
                            :x="PAD.left - 8"
                            :y="tick.y + 4"
                            text-anchor="end"
                        >
                            {{ tick.label }}
                        </text>
                    </template>
                    <text
                        v-for="point in points"
                        :key="point.month"
                        :x="point.x"
                        :y="H - 6"
                        text-anchor="middle"
                        :data-on="
                            active?.month === point.month ? '' : undefined
                        "
                    >
                        {{ financeMonthName(point.month, locale) }}
                    </text>
                </g>
                <path class="fin-trend-area" :d="areaPath" />
                <path class="fin-trend-line" :d="linePath" />
                <g v-if="active">
                    <line
                        class="fin-trend-cursor"
                        :x1="active.x"
                        :x2="active.x"
                        :y1="PAD.top"
                        :y2="PAD.top + plotH"
                    />
                    <circle
                        class="fin-trend-halo"
                        :cx="active.x"
                        :cy="active.y"
                        r="11"
                    />
                    <circle
                        class="fin-trend-dot"
                        :cx="active.x"
                        :cy="active.y"
                        r="5"
                    />
                </g>
            </svg>
            <div
                v-if="active"
                class="fin-trend-tip"
                :style="{
                    left: `${(active.x / W) * 100}%`,
                    top: `${(active.y / H) * 100}%`,
                }"
            >
                <small>{{
                    financeMonthName(active.month, locale, 'long')
                }}</small>
                <b>{{ money(active.revenue) }}</b>
            </div>
        </div>
    </section>
</template>

<style scoped>
.fin-trend {
    display: flex;
    flex-direction: column;
    gap: 10px;
}
.fin-trend-head {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    justify-content: space-between;
    gap: 10px;
}
.fin-trend-total {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    margin-top: 6px;
}
.fin-trend-total strong {
    font-size: 30px;
    font-weight: var(--fin-figure-weight, 700);
    letter-spacing: -0.01em;
}
.fin-trend-total small {
    color: var(--fin-muted);
    font-size: 12px;
}
.fin-trend-plot {
    position: relative;
}
.fin-trend-plot svg {
    display: block;
    width: 100%;
    height: auto;
    overflow: visible;
    touch-action: none;
}
.fin-trend-grid line {
    stroke: var(--fin-line);
    stroke-dasharray: 3 5;
}
.fin-trend-grid text {
    fill: var(--fin-muted);
    font-size: 11px;
}
.fin-trend-grid text[data-on] {
    fill: var(--fin-text);
    font-weight: 700;
}
.fin-trend-stop-top {
    stop-color: var(--fin-chart-line, var(--fin-accent));
    stop-opacity: var(--fin-chart-area-opacity, 0.35);
}
.fin-trend-stop-bottom {
    stop-color: var(--fin-chart-line, var(--fin-accent));
    stop-opacity: 0;
}
.fin-trend-area {
    fill: url(#fin-trend-fill);
}
.fin-trend-line {
    fill: none;
    stroke: var(--fin-chart-line, var(--fin-accent));
    stroke-width: 2.5;
    stroke-linecap: round;
    filter: var(--fin-line-glow, none);
}
.fin-trend-cursor {
    stroke: var(--fin-text);
    stroke-dasharray: 2 4;
    opacity: 0.55;
}
.fin-trend-halo {
    fill: var(--fin-chart-line, var(--fin-accent));
    opacity: 0.25;
}
.fin-trend-dot {
    fill: var(--fin-card);
    stroke: var(--fin-text);
    stroke-width: 2.5;
}
.fin-trend-tip {
    position: absolute;
    display: grid;
    border: 1px solid var(--fin-card-border, var(--fin-line));
    border-radius: 10px;
    background: color-mix(in srgb, var(--fin-card) 88%, transparent);
    padding: 5px 10px;
    pointer-events: none;
    transform: translate(-50%, calc(-100% - 18px));
    white-space: nowrap;
    backdrop-filter: blur(8px);
}
.fin-trend-tip small {
    color: var(--fin-muted);
    font-size: 10px;
}
.fin-trend-tip b {
    font-size: 14px;
}
</style>
