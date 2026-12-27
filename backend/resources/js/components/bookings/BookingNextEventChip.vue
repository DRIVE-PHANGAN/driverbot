<script setup lang="ts">
import { ArrowDownLeft, ArrowUpRight, MapPin } from '@lucide/vue';
import { computed } from 'vue';
import { useLocale } from '@/composables/useLocale';
import { formatWeekdayDate, relativeDayKey } from '@/lib/bookings';
import type { BookingNextEvent } from '@/types';

const props = defineProps<{ event: BookingNextEvent; today: string }>();

const { t } = useLocale();

const day = computed(() => {
    const key = relativeDayKey(props.event.date, props.today);

    return key ? t(key) : formatWeekdayDate(props.event.date);
});

const tone = computed(() =>
    props.event.overdue || props.event.late
        ? 'border-rose-500/40 bg-rose-500/10 text-rose-700 dark:text-rose-300'
        : props.event.type === 'pickup'
          ? 'border-violet-500/30 bg-violet-500/10 text-violet-700 dark:text-violet-300'
          : 'border-cyan-500/30 bg-cyan-500/10 text-cyan-700 dark:text-cyan-300',
);
</script>

<template>
    <span
        class="inline-flex max-w-full items-center gap-1 rounded-full border px-2 py-0.5 text-xs font-medium whitespace-nowrap"
        :class="tone"
        :data-next-event="event.type"
    >
        <component
            :is="event.type === 'pickup' ? ArrowUpRight : ArrowDownLeft"
            class="size-3.5 shrink-0"
        />
        {{ t(event.type === 'pickup' ? 'Pickup' : 'Return') }} ·
        <span class="first-letter:uppercase">{{ day }}</span
        ><span v-if="event.time">, {{ event.time }}</span>
        <span v-if="event.overdue || event.late">· {{ t('Late') }}</span>
        <MapPin
            v-if="event.delivery_required"
            class="size-3.5 shrink-0"
            :aria-label="t('Delivery')"
        />
    </span>
</template>
