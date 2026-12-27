<script setup lang="ts">
import { computed } from 'vue';
import { useLocale } from '@/composables/useLocale';
import type { VehicleCoverageSummary } from '@/types';

const props = defineProps<{
    coverage: Pick<VehicleCoverageSummary, 'status' | 'days_left'>;
}>();

const { t } = useLocale();

const label = computed(() => {
    const days = props.coverage.days_left;

    if (props.coverage.status === 'expired') {
        return t('Expired');
    }

    if (days === 0) {
        return t('Ends today');
    }

    return props.coverage.status === 'soon'
        ? t(':count days left', { count: days })
        : t('Valid');
});
</script>

<template>
    <span
        class="rounded border px-1.5 py-0.5 text-[11px] leading-none whitespace-nowrap"
        :class="{
            'border-red-200 bg-red-50 text-red-800':
                coverage.status === 'expired',
            'border-amber-200 bg-amber-50 text-amber-800':
                coverage.status === 'soon',
            'border-emerald-200 bg-emerald-50 text-emerald-800':
                coverage.status === 'ok',
        }"
        :data-coverage-status="coverage.status"
        >{{ label }}</span
    >
</template>
