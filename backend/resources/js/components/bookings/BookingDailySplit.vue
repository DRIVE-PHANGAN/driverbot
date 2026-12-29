<script setup lang="ts">
import { computed } from 'vue';
import { useLocale } from '@/composables/useLocale';
import { formatMoney } from '@/lib/bookings';
import { dailySplit } from '@/lib/rentalAverage';

/** Rule: a booking total is never shown without its days and price per day. */
const props = defineProps<{
    total: number | string | null | undefined;
    days: number | null | undefined;
    currency?: string | null;
}>();
const { t } = useLocale();
const split = computed(() => dailySplit(props.total, props.days));
</script>

<template>
    <span
        v-if="split"
        class="block text-xs font-normal text-muted-foreground tabular-nums"
        data-daily-split
        >{{
            t(':count days × :amount per day', {
                count: split.days,
                amount: formatMoney(split.perDay, currency || 'THB'),
            })
        }}</span
    >
</template>
