<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import VehicleCoverageBadge from '@/components/vehicles/VehicleCoverageBadge.vue';
import { useLocale } from '@/composables/useLocale';
import { formatDate } from '@/lib/bookings';
import type { VehicleCoverageKind, VehicleCoverageSummary } from '@/types';

/** Fleet column: insurance and tax dates, and the chassis number from the green book. */
defineProps<{
    coverages: VehicleCoverageSummary[];
    chassisNumber: string | null | undefined;
    engineNumber: string | null | undefined;
    href: string;
}>();

const { t } = useLocale();

const kindLabels: Record<VehicleCoverageKind, string> = {
    insurance: 'Insurance',
    compulsory: 'Compulsory',
    tax: 'Tax',
};
</script>

<template>
    <div class="min-w-60 text-xs" data-fleet-documents>
        <dl
            v-if="coverages.length || chassisNumber"
            class="grid grid-cols-[auto_1fr] items-center gap-x-2 gap-y-1"
        >
            <template v-for="coverage in coverages" :key="coverage.kind">
                <dt class="text-muted-foreground">
                    {{ t(kindLabels[coverage.kind]) }}
                </dt>
                <dd
                    class="flex items-center gap-1.5 whitespace-nowrap tabular-nums"
                    :data-fleet-coverage="coverage.kind"
                >
                    {{ formatDate(coverage.valid_until) }}
                    <VehicleCoverageBadge
                        v-if="coverage.status !== 'ok'"
                        :coverage="coverage"
                    />
                </dd>
            </template>
            <template v-if="chassisNumber">
                <dt class="text-muted-foreground">{{ t('Chassis') }}</dt>
                <dd
                    class="truncate font-mono text-[11px]"
                    :title="
                        engineNumber
                            ? `${t('Engine number')}: ${engineNumber}`
                            : ''
                    "
                    data-fleet-chassis
                >
                    {{ chassisNumber }}
                </dd>
            </template>
        </dl>
        <Link
            v-else
            :href="href"
            class="text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
            >{{ t('No documents yet') }}</Link
        >
    </div>
</template>
