<script setup lang="ts">
import { computed } from 'vue';
import { useLocale } from '@/composables/useLocale';

/**
 * Average price per day shown inside the right edge of a package-total input.
 * The parent wraps the input in a `relative` box and leaves right padding.
 */
const props = defineProps<{
    total: number | string | null | undefined;
    days: number;
}>();
const { t, locale } = useLocale();

const perDay = computed(() => {
    const total = Number(props.total);

    if (
        props.total === '' ||
        props.total == null ||
        !Number.isFinite(total) ||
        total <= 0 ||
        props.days <= 0
    ) {
        return null;
    }

    return new Intl.NumberFormat(locale.value === 'ru' ? 'ru-RU' : 'en-US', {
        maximumFractionDigits: 0,
    }).format(Math.round(total / props.days));
});
</script>

<template>
    <span
        v-if="perDay"
        class="pointer-events-none absolute top-1/2 right-3 -translate-y-1/2 text-xs whitespace-nowrap text-muted-foreground tabular-nums"
        data-per-day-hint
        >{{ t(':amount/day', { amount: perDay }) }}</span
    >
</template>
