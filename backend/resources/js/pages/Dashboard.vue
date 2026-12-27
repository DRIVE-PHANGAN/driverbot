<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    ArrowUpRight,
    Bike,
    CheckCircle2,
    Clock3,
    Plus,
    TimerOff,
} from '@lucide/vue';
import { computed } from 'vue';
import DashboardAgenda from '@/components/dashboard/DashboardAgenda.vue';
import DashboardAttention from '@/components/dashboard/DashboardAttention.vue';
import type { DashboardAttentionData } from '@/components/dashboard/DashboardAttention.vue';
import DashboardCharts from '@/components/dashboard/DashboardCharts.vue';
import type { DashboardChartsData } from '@/components/dashboard/DashboardCharts.vue';
import DashboardKpis from '@/components/dashboard/DashboardKpis.vue';
import { Button } from '@/components/ui/button';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';
import { useLocale } from '@/composables/useLocale';
import { formatWeekdayDate } from '@/lib/bookings';
import type { BookingListItem } from '@/types';
import { dashboard } from '@/routes';

const props = defineProps<{
    today: string;
    now: string;
    summary: {
        pending: number;
        pickups_today: number;
        returns_today: number;
        overdue: number;
        active: number;
        completed?: number;
        available_vehicles: number;
        active_vehicles: number;
    };
    agenda: BookingListItem[];
    attention: DashboardAttentionData;
    fleetByType: Array<{ type: string; total: number; free: number }>;
    slowRequestMinutes: number;
    charts: DashboardChartsData;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Dashboard',
                href: dashboard(),
            },
        ],
    },
});

const { t } = useLocale();
const { canManage } = useAdminCapabilities();

const tiles = computed(() => [
    {
        key: 'pending',
        label: 'Pending review',
        value: String(props.summary.pending),
        icon: Clock3,
        tone: 'text-amber-600',
        href: '/bookings?scope=requests',
        alert: false,
    },
    {
        key: 'today',
        label: 'Today: pickups / returns',
        value: `${props.summary.pickups_today} / ${props.summary.returns_today}`,
        icon: ArrowUpRight,
        tone: 'text-violet-600',
        href: '/bookings?scope=today',
        alert: false,
    },
    {
        key: 'active',
        label: 'Active rentals',
        value: String(props.summary.active),
        icon: CheckCircle2,
        tone: 'text-cyan-600',
        href: '/bookings?scope=all&status=active',
        alert: false,
    },
    {
        key: 'available',
        label: 'Available today',
        value: String(props.summary.available_vehicles),
        suffix: `/ ${props.summary.active_vehicles}`,
        icon: Bike,
        tone: 'text-emerald-600',
        href: '/timeline',
        alert: false,
    },
    {
        key: 'overdue',
        label: 'Overdue',
        value: String(props.summary.overdue),
        icon: TimerOff,
        tone:
            props.summary.overdue > 0
                ? 'text-rose-600'
                : 'text-muted-foreground',
        href: '/bookings?scope=overdue',
        alert: props.summary.overdue > 0,
    },
]);
</script>

<template>
    <Head :title="t('Dashboard')" />

    <div class="flex min-w-0 flex-1 flex-col">
        <header
            class="flex flex-col gap-4 border-b px-4 py-5 sm:flex-row sm:items-center sm:justify-between sm:px-6 lg:px-8"
        >
            <div>
                <p class="text-sm text-muted-foreground capitalize">
                    {{ formatWeekdayDate(today) }} · {{ now }}
                </p>
                <h1 class="text-2xl font-semibold">{{ t('Operations') }}</h1>
            </div>
            <div class="flex flex-wrap gap-2">
                <Button as-child variant="outline">
                    <Link href="/bookings">{{ t('All bookings') }}</Link>
                </Button>
                <Button as-child>
                    <Link href="/bookings/create"
                        ><Plus />{{ t('New booking') }}</Link
                    >
                </Button>
            </div>
        </header>

        <section class="grid border-b sm:grid-cols-2 lg:grid-cols-5">
            <Link
                v-for="tile in tiles"
                :key="tile.key"
                :href="tile.href"
                class="flex items-center gap-3 border-b px-4 py-4 transition-colors duration-350 hover:bg-muted/30 motion-reduce:transition-none sm:border-r lg:border-b-0 lg:px-5"
                :class="[
                    tile.alert ? 'bg-rose-500/5' : '',
                    tile.key === 'overdue' ? 'sm:col-span-2 lg:col-span-1' : '',
                ]"
                :data-dashboard-tile="tile.key"
            >
                <component :is="tile.icon" class="size-5" :class="tile.tone" />
                <div>
                    <p class="text-xs text-muted-foreground">
                        {{ t(tile.label) }}
                    </p>
                    <p
                        class="text-xl font-semibold tabular-nums"
                        :class="tile.alert ? 'text-rose-600' : ''"
                    >
                        {{ tile.value }}
                        <span
                            v-if="tile.suffix"
                            class="text-sm font-normal text-muted-foreground"
                            >{{ tile.suffix }}</span
                        >
                    </p>
                </div>
            </Link>
        </section>

        <DashboardAttention
            :attention="attention"
            :today="today"
            :slow-request-minutes="slowRequestMinutes"
        />

        <DashboardAgenda
            :agenda="agenda"
            :today="today"
            :can-manage="canManage"
        />

        <DashboardKpis :charts="charts" :fleet-by-type="fleetByType" />

        <div
            class="flex flex-wrap items-center justify-between gap-2 border-b px-4 py-3 text-sm sm:px-6 lg:px-8"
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

        <DashboardCharts :charts="charts" />
    </div>
</template>
