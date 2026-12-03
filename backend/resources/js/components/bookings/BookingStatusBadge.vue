<script setup lang="ts">
import { Badge } from '@/components/ui/badge';
import { useLocale } from '@/composables/useLocale';
import { bookingStatusClasses, bookingStatusLabels } from '@/lib/bookings';
import { timelineColorStyle } from '@/lib/timeline';
import type { BookingStatus } from '@/types';

defineProps<{ status: BookingStatus; color?: string }>();

const { t } = useLocale();
</script>

<template>
    <Badge
        variant="outline"
        :class="bookingStatusClasses[status]"
        :style="timelineColorStyle(color)"
    >
        {{ t(bookingStatusLabels[status]) }}
    </Badge>
</template>
