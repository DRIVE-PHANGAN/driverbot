<script setup lang="ts">
import { computed } from 'vue';
import type { VehicleRow } from '@/components/finance/FinanceFleetTable.vue';
import { useLocale } from '@/composables/useLocale';
import { financeMoney } from '@/lib/finance';

const props = defineProps<{ vehicles: VehicleRow[]; utilization: number }>();

const { t, locale } = useLocale();
const money = (value: number): string => financeMoney(value, locale.value);

const active = computed(() =>
    props.vehicles.filter((vehicle) => vehicle.is_active),
);
// Best earners, and the vehicles that stood idle most often.
const leaders = computed(() =>
    [...active.value].sort((a, b) => b.revenue - a.revenue).slice(0, 4),
);
const laggards = computed(() => {
    const taken = new Set(leaders.value.map((vehicle) => vehicle.id));

    return [...active.value]
        .filter((vehicle) => !taken.has(vehicle.id))
        .sort((a, b) => a.utilization - b.utilization)
        .slice(0, 4);
});
const groups = computed(() => [
    { key: 'leaders', title: 'Top earners', list: leaders.value },
    { key: 'laggards', title: 'Idle most', list: laggards.value },
]);

function showAll(): void {
    document
        .querySelector('[data-finance-vehicles]')
        ?.scrollIntoView({ behavior: 'smooth', block: 'start' });
}
</script>

<template>
    <section class="fin-card fin-movers" data-finance-movers>
        <h2>
            {{ t('Fleet leaders') }}
            <button type="button" class="fin-link" @click="showAll">
                {{ t('View all') }} →
            </button>
        </h2>
        <div class="fin-movers-cols">
            <div v-for="group in groups" :key="group.key">
                <p class="fin-movers-title">{{ t(group.title) }}</p>
                <ul>
                    <li v-for="vehicle in group.list" :key="vehicle.id">
                        <span class="fin-movers-icon">
                            <img
                                v-if="vehicle.icon_url"
                                :src="vehicle.icon_url"
                                alt=""
                                loading="lazy"
                            />
                            <b v-else>{{ vehicle.name.charAt(0) }}</b>
                        </span>
                        <span class="fin-movers-name"
                            >{{ vehicle.name
                            }}<small>{{ vehicle.code }}</small></span
                        >
                        <span class="fin-movers-money">{{
                            money(vehicle.revenue)
                        }}</span>
                        <span
                            class="fin-chip"
                            :data-trend="
                                vehicle.utilization >= utilization
                                    ? 'up'
                                    : 'down'
                            "
                            >{{
                                vehicle.utilization >= utilization ? '▲' : '▼'
                            }}
                            {{ Math.round(vehicle.utilization) }}%</span
                        >
                    </li>
                    <li v-if="!group.list.length" class="fin-note">—</li>
                </ul>
            </div>
        </div>
    </section>
</template>

<style scoped>
.fin-movers h2 {
    align-items: center;
}
.fin-link {
    color: var(--fin-accent);
    font-size: 12px;
    font-weight: 600;
}
.fin-link:hover {
    text-decoration: underline;
}
.fin-movers-cols {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px 24px;
    margin-top: 10px;
}
.fin-movers-title {
    margin-bottom: 4px;
    color: var(--fin-muted);
    font-size: 11px;
    letter-spacing: 0.06em;
    text-transform: uppercase;
}
.fin-movers li {
    display: grid;
    grid-template-columns: 34px minmax(0, 1fr) auto 64px;
    align-items: center;
    gap: 10px;
    border-bottom: 1px solid var(--fin-line);
    padding: 9px 0;
    font-size: 13px;
}
.fin-movers li:last-child {
    border-bottom: 0;
}
.fin-movers-icon {
    display: grid;
    width: 34px;
    height: 34px;
    place-items: center;
    overflow: hidden;
    border-radius: 50%;
    background: color-mix(in srgb, var(--fin-accent) 22%, transparent);
    color: var(--fin-text);
    font-size: 13px;
}
.fin-movers-icon img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}
.fin-movers-name {
    overflow: hidden;
    font-weight: 600;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.fin-movers-name small {
    margin-left: 6px;
    color: var(--fin-muted);
    font-size: 11px;
    font-weight: 400;
}
.fin-movers-money {
    font-variant-numeric: tabular-nums;
}
.fin-movers .fin-chip {
    justify-self: end;
}
@media (max-width: 900px) {
    .fin-movers-cols {
        grid-template-columns: minmax(0, 1fr);
    }
}
</style>
