import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

export function useAdminCapabilities() {
    const page = usePage();
    const canManage = computed(
        () => page.props.adminCapabilities?.manage === true,
    );
    const canReviewBookings = computed(
        () => page.props.adminCapabilities?.review_bookings === true,
    );
    const canOverrideRentalPolicy = computed(
        () => page.props.adminCapabilities?.override_rental_policy === true,
    );

    const canCreateBookings = computed(
        () => page.props.adminCapabilities?.create_bookings === true,
    );
    const canQuoteForAdmin = computed(
        () => page.props.adminCapabilities?.quote_for_admin === true,
    );
    const canManualPriceOnCreate = computed(
        () => page.props.adminCapabilities?.manual_price_on_create === true,
    );
    const canExtendBookings = computed(
        () => page.props.adminCapabilities?.extend_bookings === true,
    );
    const canViewTimeline = computed(
        () => page.props.adminCapabilities?.view_timeline === true,
    );
    const canViewFinance = computed(
        () => page.props.adminCapabilities?.view_finance === true,
    );
    const canDeleteRecords = computed(
        () => page.props.adminCapabilities?.delete_records === true,
    );
    const canMaintainFleet = computed(
        () => page.props.adminCapabilities?.maintain_fleet === true,
    );

    return {
        canManage,
        canReviewBookings,
        canOverrideRentalPolicy,
        canCreateBookings,
        canQuoteForAdmin,
        canManualPriceOnCreate,
        canExtendBookings,
        canViewTimeline,
        canViewFinance,
        canDeleteRecords,
        canMaintainFleet,
    };
}
