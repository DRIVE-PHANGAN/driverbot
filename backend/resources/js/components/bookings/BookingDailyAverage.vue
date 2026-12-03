<script setup lang="ts">
import { computed } from 'vue';
import { useLocale } from '@/composables/useLocale';
import { averageRentalRate } from '@/lib/rentalAverage';
const props = defineProps<{
    total: number | string | null;
    days: number;
    currency: string;
}>();
const { t, locale } = useLocale();
const average = computed(() => averageRentalRate(props.total, props.days));
const formatted = computed(() =>
    average.value === null
        ? t('Not set')
        : new Intl.NumberFormat(locale.value === 'ru' ? 'ru-RU' : 'en-US', {
              style: 'currency',
              currency: props.currency,
              maximumFractionDigits: 0,
          }).format(average.value),
);
</script>
<template>
    <dl
        class="grid min-w-0 gap-2 text-sm sm:grid-cols-2"
        data-rental-average
        :data-average="average"
        :data-days="days"
    >
        <div class="min-w-0">
            <dt class="text-muted-foreground">{{ t('Rental days') }}</dt>
            <dd class="font-medium tabular-nums">{{ days }}</dd>
        </div>
        <div class="min-w-0">
            <dt class="text-muted-foreground">
                {{ t('Average per rental day') }}
            </dt>
            <dd class="font-medium break-words tabular-nums">
                {{ formatted }}
            </dd>
        </div>
    </dl>
</template>
