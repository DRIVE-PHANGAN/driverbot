<script setup lang="ts">
import { computed } from 'vue';
import BookingManagement from '@/components/bookings/BookingManagement.vue';
import BookingReview from '@/components/bookings/BookingReview.vue';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';
import type {
    BookingDetail,
    BookingReviewDetail,
    TimelineStatusColors,
} from '@/types';

const props = defineProps<{
    booking: BookingDetail | BookingReviewDetail;
    return_to: string | null;
    status_colors?: TimelineStatusColors;
}>();
defineOptions({
    layout: { breadcrumbs: [{ title: 'Bookings', href: '/bookings' }] },
});
const { canManage, canReviewBookings } = useAdminCapabilities();
const managedBooking = computed(() =>
    canManage.value ? (props.booking as BookingDetail) : null,
);
</script>

<template>
    <BookingManagement
        v-if="managedBooking"
        :booking="managedBooking"
        :return_to="return_to"
        :status-colors="status_colors"
    />
    <BookingReview v-else-if="canReviewBookings" :booking="booking" />
</template>
