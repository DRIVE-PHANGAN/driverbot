<script setup lang="ts">
import { computed } from 'vue';
import { useLocale } from '@/composables/useLocale';
import { financePlain } from '@/lib/finance';
import type { FinancePeriod, FinanceTotals } from '@/lib/financeWidgets';

const props = defineProps<{ totals: FinanceTotals; period: FinancePeriod }>();

const { t, locale } = useLocale();
const plain = (value: number): string => financePlain(value, locale.value);

// Every vehicle-day of the period: rented, in service or free.
const capacity = computed(() =>
    Math.max(0, props.totals.vehicles * props.period.days),
);
const parts = computed(() => {
    const rented = Math.min(props.totals.rented_days, capacity.value);
    const service = Math.min(
        props.totals.maintenance_days,
        capacity.value - rented,
    );
    const free = Math.max(0, capacity.value - rented - service);

    return [
        { key: 'rented', label: 'Rented', days: rented },
        { key: 'service', label: 'In service', days: service },
        { key: 'free', label: 'Free', days: free },
    ].map((part) => ({
        ...part,
        share: capacity.value > 0 ? (part.days / capacity.value) * 100 : 0,
    }));
});
const share = computed(() => parts.value[0].share);

// The dial: capsules along a half circle, lit up to the share.
const CAPSULES = 26;
const capsules = computed(() =>
    Array.from({ length: CAPSULES }, (_, index) => {
        const angle = Math.PI - (index / (CAPSULES - 1)) * Math.PI;

        return {
            index,
            x1: 100 + Math.cos(angle) * 62,
            y1: 100 - Math.sin(angle) * 62,
            x2: 100 + Math.cos(angle) * 88,
            y2: 100 - Math.sin(angle) * 88,
            on: index < Math.round((share.value / 100) * CAPSULES),
        };
    }),
);

// Segmented strip of 40 cells, coloured by part.
const CELLS = 40;
const cells = computed(() => {
    const list: string[] = [];
    let used = 0;

    parts.value.forEach((part, index) => {
        const count =
            index === parts.value.length - 1
                ? CELLS - used
                : Math.round((part.share / 100) * CELLS);
        list.push(...Array<string>(Math.max(0, count)).fill(part.key));
        used += Math.max(0, count);
    });

    return list.slice(0, CELLS);
});
</script>

<template>
    <section class="fin-card fin-days" data-finance-fleet-days>
        <h2>
            {{ t('Fleet days') }}
            <small>{{ plain(capacity) }} {{ t('vehicle-days') }}</small>
        </h2>
        <div class="fin-dial">
            <svg viewBox="0 0 200 112" aria-hidden="true">
                <line
                    v-for="capsule in capsules"
                    :key="capsule.index"
                    :x1="capsule.x1"
                    :y1="capsule.y1"
                    :x2="capsule.x2"
                    :y2="capsule.y2"
                    :data-on="capsule.on ? '' : undefined"
                />
            </svg>
            <strong>{{ share.toFixed(1) }}%</strong>
            <span class="fin-dial-min">0</span>
            <span class="fin-dial-max">100</span>
        </div>
        <div class="fin-cells" aria-hidden="true">
            <i v-for="(cell, index) in cells" :key="index" :data-part="cell" />
        </div>
        <dl class="fin-days-legend">
            <div v-for="part in parts" :key="part.key">
                <dt><i :data-part="part.key" />{{ t(part.label) }}</dt>
                <dd>{{ plain(part.days) }}</dd>
                <small>{{ part.share.toFixed(0) }}%</small>
            </div>
        </dl>
    </section>
</template>

<style scoped>
.fin-dial {
    position: relative;
    max-width: 300px;
    margin: 12px auto 0;
}
.fin-dial svg {
    display: block;
    width: 100%;
}
.fin-dial line {
    stroke: var(--fin-track, var(--fin-line));
    stroke-width: 9;
    stroke-linecap: round;
}
.fin-dial line[data-on] {
    stroke: var(--fin-dial-on, var(--fin-accent));
}
.fin-dial strong {
    position: absolute;
    bottom: 6px;
    left: 50%;
    font-size: 26px;
    font-weight: var(--fin-figure-weight, 700);
    transform: translateX(-50%);
}
.fin-dial span {
    position: absolute;
    bottom: -16px;
    color: var(--fin-muted);
    font-size: 11px;
}
.fin-dial-min {
    left: 12%;
}
.fin-dial-max {
    right: 9%;
}
.fin-cells {
    display: grid;
    grid-template-columns: repeat(40, minmax(0, 1fr));
    gap: 2px;
    margin-top: 28px;
}
.fin-cells i {
    height: 18px;
    border-radius: 2px;
}
[data-part='rented'] {
    background: var(--fin-dial-on, var(--fin-accent));
}
[data-part='service'] {
    background: var(--fin-warm);
}
[data-part='free'] {
    background: var(--fin-track, var(--fin-line));
}
.fin-days-legend {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 10px;
    margin-top: 14px;
}
.fin-days-legend dt {
    display: flex;
    align-items: center;
    gap: 6px;
    color: var(--fin-muted);
    font-size: 12px;
}
.fin-days-legend dt i {
    width: 10px;
    height: 10px;
    border-radius: 2px;
}
.fin-days-legend dd {
    margin-top: 4px;
    font-size: 18px;
    font-weight: var(--fin-figure-weight, 700);
}
.fin-days-legend small {
    color: var(--fin-muted);
    font-size: 11px;
}
</style>
