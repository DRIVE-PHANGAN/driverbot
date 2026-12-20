<script setup lang="ts">
import { computed } from 'vue';
import type { VehicleRow } from '@/components/finance/FinanceFleetTable.vue';
import { useLocale } from '@/composables/useLocale';
import { financeMoney } from '@/lib/finance';

const props = defineProps<{ vehicles: VehicleRow[] }>();

const { t, locale } = useLocale();
const money = (value: number): string => financeMoney(value, locale.value);

const TOP = 4;
// Income share by model: the four best models and the rest together.
const slices = computed(() => {
    const byModel = new Map<string, number>();

    for (const vehicle of props.vehicles) {
        byModel.set(
            vehicle.name,
            (byModel.get(vehicle.name) ?? 0) + vehicle.revenue,
        );
    }

    const sorted = [...byModel.entries()]
        .filter(([, value]) => value > 0)
        .sort((a, b) => b[1] - a[1]);
    const list = sorted
        .slice(0, TOP)
        .map(([label, value]) => ({ label, value }));
    const rest = sorted.slice(TOP).reduce((sum, [, value]) => sum + value, 0);

    if (rest > 0) {
        list.push({ label: t('Others'), value: rest });
    }

    return list;
});
const total = computed(() =>
    slices.value.reduce((sum, slice) => sum + slice.value, 0),
);

// Donut arcs on a circle with a circumference of 100 units, a small gap between slices.
const R = 15.9155;
const GAP = 0.8;
const arcs = computed(() => {
    let offset = 0;

    return slices.value.map((slice, index) => {
        const share = total.value > 0 ? (slice.value / total.value) * 100 : 0;
        const arc = {
            ...slice,
            index: index + 1,
            share,
            dash: `${Math.max(0, share - GAP)} ${100 - Math.max(0, share - GAP)}`,
            offset: 25 - offset,
        };
        offset += share;

        return arc;
    });
});
</script>

<template>
    <section class="fin-card fin-alloc" data-finance-allocation>
        <h2>
            {{ t('Income by model') }}
            <small>{{ t('share of income') }}</small>
        </h2>
        <div class="fin-alloc-body">
            <div class="fin-alloc-donut">
                <svg viewBox="0 0 42 42" aria-hidden="true">
                    <circle class="fin-alloc-track" cx="21" cy="21" :r="R" />
                    <circle
                        v-for="arc in arcs"
                        :key="arc.label"
                        class="fin-alloc-arc"
                        :data-series="arc.index"
                        cx="21"
                        cy="21"
                        :r="R"
                        :stroke-dasharray="arc.dash"
                        :stroke-dashoffset="arc.offset"
                    />
                </svg>
                <div>
                    <strong>{{ money(total) }}</strong>
                    <span>{{ t('Total income') }}</span>
                </div>
            </div>
            <ul>
                <li v-for="arc in arcs" :key="arc.label">
                    <i :data-series="arc.index" />
                    <span>{{ arc.label }}</span>
                    <b>{{ arc.share.toFixed(1) }}%</b>
                </li>
                <li v-if="!arcs.length" class="fin-note">
                    {{ t('No income in this period.') }}
                </li>
            </ul>
        </div>
    </section>
</template>

<style scoped>
.fin-alloc-body {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: center;
    gap: 18px;
    margin-top: 14px;
}
.fin-alloc-donut {
    position: relative;
    width: 170px;
    height: 170px;
    flex: none;
}
.fin-alloc-donut svg {
    width: 100%;
    height: 100%;
}
.fin-alloc-donut circle {
    fill: none;
    stroke-width: 5.2;
}
.fin-alloc-track {
    stroke: var(--fin-track, var(--fin-line));
}
.fin-alloc-donut > div {
    position: absolute;
    inset: 0;
    display: grid;
    place-content: center;
    text-align: center;
}
.fin-alloc-donut strong {
    font-size: 17px;
    font-weight: var(--fin-figure-weight, 700);
}
.fin-alloc-donut span {
    color: var(--fin-muted);
    font-size: 11px;
}
.fin-alloc ul {
    display: grid;
    min-width: 170px;
    flex: 1;
    gap: 10px;
}
.fin-alloc li {
    display: grid;
    grid-template-columns: 10px 1fr auto;
    align-items: center;
    gap: 10px;
    font-size: 13px;
}
.fin-alloc li i {
    width: 10px;
    height: 10px;
    border-radius: 50%;
}
.fin-alloc li span {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
[data-series='1'] {
    stroke: var(--fin-series-1);
    background: var(--fin-series-1);
}
[data-series='2'] {
    stroke: var(--fin-series-2);
    background: var(--fin-series-2);
}
[data-series='3'] {
    stroke: var(--fin-series-3);
    background: var(--fin-series-3);
}
[data-series='4'] {
    stroke: var(--fin-series-4);
    background: var(--fin-series-4);
}
[data-series='5'] {
    stroke: var(--fin-series-5);
    background: var(--fin-series-5);
}
</style>
