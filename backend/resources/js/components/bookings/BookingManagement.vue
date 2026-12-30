<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    AlertTriangle,
    ArrowLeft,
    ArrowUpDown,
    Banknote,
    CalendarRange,
    Check,
    ClipboardList,
    Download,
    FileText,
    FilePlus2,
    Flag,
    History,
    MessageSquareText,
    Pencil,
    Play,
    RefreshCw,
    Save,
    SquareCheckBig,
    Trash2,
    UserRound,
    XCircle,
} from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import AdminSelect from '@/components/AdminSelect.vue';
import FileDropZone from '@/components/FileDropZone.vue';
import RentalPolicyOverride from '@/components/bookings/RentalPolicyOverride.vue';
import BookingVehiclePhotos from '@/components/bookings/BookingVehiclePhotos.vue';
import BookingVehicleCalendar from '@/components/bookings/BookingVehicleCalendar.vue';
import BookingVehicleChange from '@/components/bookings/BookingVehicleChange.vue';
import BookingAddVehicle from '@/components/bookings/BookingAddVehicle.vue';
import BookingGroupPanel from '@/components/bookings/BookingGroupPanel.vue';
import BookingSwapChain from '@/components/bookings/BookingSwapChain.vue';
import BookingSwapVehicle from '@/components/bookings/BookingSwapVehicle.vue';
import BookingContacts from '@/components/bookings/BookingContacts.vue';
import BookingOfferLink from '@/components/bookings/BookingOfferLink.vue';
import BookingShareCard from '@/components/bookings/BookingShareCard.vue';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';
import BookingExtension from '@/components/bookings/BookingExtension.vue';
import BookingExtensionHistory from '@/components/bookings/BookingExtensionHistory.vue';
import BookingStatusBadge from '@/components/bookings/BookingStatusBadge.vue';
import BookingDeliveryFees from '@/components/bookings/BookingDeliveryFees.vue';
import BookingReturnTime from '@/components/bookings/BookingReturnTime.vue';
import BookingChangeLog from '@/components/bookings/BookingChangeLog.vue';
import BookingDetailsEditor from '@/components/bookings/BookingDetailsEditor.vue';
import BookingIncidentEditor from '@/components/bookings/BookingIncidentEditor.vue';
import PriceBreakdown from '@/components/bookings/PriceBreakdown.vue';
import PanelMoveButtons from '@/components/pricing/PanelMoveButtons.vue';
import {
    readDisplayPreference,
    saveDisplayPreference,
} from '@/lib/displayPreferences';
import BookingDailyAverage from '@/components/bookings/BookingDailyAverage.vue';
import AdminDateInput from '@/components/AdminDateInput.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useLocale } from '@/composables/useLocale';
import {
    bookingSourceLabels,
    bookingStatusLabels,
    formatDate,
    formatDateTime,
    formatMoney,
    shortBookingId,
} from '@/lib/bookings';
import type {
    BookingDetail,
    BookingWindowAction,
    BookingStatus,
    PriceQuote,
    TimelineOccupancyStatus,
    TimelineStatusColors,
} from '@/types';

const props = defineProps<{
    booking: BookingDetail;
    return_to: string | null;
    statusColors?: TimelineStatusColors;
    /** Shown inside the booking window over the timeline, not as a page. */
    embedded?: boolean;
    /** Window only: the action picked in the timeline menu, opened right away. */
    initialAction?: BookingWindowAction | null;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Bookings', href: '/bookings' }],
    },
});

const currentPrice = computed(() => props.booking.price_snapshots[0] ?? null);
const backHref = computed(() => props.return_to ?? '/bookings');
const { t } = useLocale();
const { canOverrideRentalPolicy, canDeleteRecords } = useAdminCapabilities();

const createdByKinds: Record<string, string> = {
    admin: 'Administrator',
    customer: 'Client',
    service: 'Connected service',
    system: 'System',
    unknown: 'Unknown',
};
const actionForm = useForm({});
// Panel order on the booking page is a personal layout preference saved in the
// administrator's account (like the pricing sections). Each column has its own order.
const BOOKING_PANEL_ORDER_KEY = 'booking_panel_order';
const defaultBookingPanels = {
    main: ['photos', 'calendar', 'contacts', 'details', 'price', 'history'],
    aside: ['customer', 'notes', 'documents'],
} as const;
type BookingPanelColumn = keyof typeof defaultBookingPanels;
const bookingPanelOrder = ref<Record<BookingPanelColumn, string[]>>({
    main: [...defaultBookingPanels.main],
    aside: [...defaultBookingPanels.aside],
});
const arrangingPanels = ref(false);
function completeOrder(saved: unknown, defaults: readonly string[]): string[] {
    // Keep the saved order of known panels; a renamed panel never disappears
    // and a new panel joins at its default place.
    if (!Array.isArray(saved)) {
        return [...defaults];
    }

    const order = (saved as unknown[]).filter(
        (id, index, all): id is string =>
            typeof id === 'string' &&
            defaults.includes(id) &&
            all.indexOf(id) === index,
    );
    defaults.forEach((id, index) => {
        if (!order.includes(id)) {
            order.splice(Math.min(index, order.length), 0, id);
        }
    });

    return order;
}
{
    const saved = readDisplayPreference(BOOKING_PANEL_ORDER_KEY) as {
        main?: unknown;
        aside?: unknown;
    } | null;
    bookingPanelOrder.value = {
        main: completeOrder(saved?.main, defaultBookingPanels.main),
        aside: completeOrder(saved?.aside, defaultBookingPanels.aside),
    };
}
function bookingPanelStyle(column: BookingPanelColumn, id: string) {
    return { order: bookingPanelOrder.value[column].indexOf(id) + 1 };
}
function canMoveBookingPanel(
    column: BookingPanelColumn,
    id: string,
    delta: -1 | 1,
): boolean {
    const target = bookingPanelOrder.value[column].indexOf(id) + delta;

    return target >= 0 && target < bookingPanelOrder.value[column].length;
}
function moveBookingPanel(
    column: BookingPanelColumn,
    id: string,
    delta: -1 | 1,
): void {
    if (!canMoveBookingPanel(column, id, delta)) {
        return;
    }

    const next = [...bookingPanelOrder.value[column]];
    const index = next.indexOf(id);
    [next[index], next[index + delta]] = [next[index + delta], next[index]];
    bookingPanelOrder.value = { ...bookingPanelOrder.value, [column]: next };
    saveDisplayPreference(BOOKING_PANEL_ORDER_KEY, bookingPanelOrder.value);
}
function resetBookingPanels(): void {
    bookingPanelOrder.value = {
        main: [...defaultBookingPanels.main],
        aside: [...defaultBookingPanels.aside],
    };
    saveDisplayPreference(BOOKING_PANEL_ORDER_KEY, bookingPanelOrder.value);
}
const datesOpen = ref(false);
const priceOpen = ref(false);
const recalculateOpen = ref(false);
const noteOpen = ref(false);
const cancelOpen = ref(false);
const noShowOpen = ref(false);
const completeOpen = ref(false);
const completionLoading = ref(false);
const completionLoaded = ref(false);
const restoreOpen = ref(false);
const restoreNotice = ref('');
const restoreForm = useForm({
    reason: '',
    completion_history_id: props.booking.completion_history_id ?? null,
});
function refreshCompletion(): void {
    if (completionLoading.value) {
        return;
    }

    // The window fetched this booking just now and fetches it again after
    // every change, so there is no page prop to reload.
    if (props.embedded) {
        completionLoaded.value = true;

        return;
    }

    completionLoaded.value = false;
    completionLoading.value = true;
    router.reload({
        only: ['booking'],
        onSuccess: () => {
            completionLoaded.value = true;
        },
        onFinish: () => {
            completionLoading.value = false;
        },
    });
}

function openCompletion(): void {
    actionForm.clearErrors();
    completeOpen.value = true;
    refreshCompletion();
}

function completeRental(): void {
    if (!completionLoaded.value || !props.booking.actions.complete) {
        return;
    }

    actionForm.post(
        withReturnTo(`/bookings/${props.booking.public_id}/complete`),
        {
            preserveScroll: true,
            onSuccess: () => {
                completeOpen.value = false;
            },
        },
    );
}
function restoreCompletion(): void {
    restoreForm.reason = restoreForm.reason.trim();
    restoreForm.post(
        withReturnTo(`/bookings/${props.booking.public_id}/restore-completion`),
        {
            preserveScroll: true,
            onSuccess: () => {
                restoreOpen.value = false;
                restoreNotice.value = '';
                restoreForm.reset();
            },
        },
    );
}

function openRestoreCompletion(): void {
    restoreForm.reset('reason');
    restoreForm.clearErrors();
    restoreForm.completion_history_id =
        props.booking.completion_history_id ?? null;
    restoreNotice.value = '';
    restoreOpen.value = true;
}
watch(
    () => [
        props.booking.public_id,
        props.booking.status,
        props.booking.completion_history_id,
    ],
    () => {
        if (
            restoreOpen.value &&
            (props.booking.status !== 'completed' ||
                props.booking.completion_history_id !==
                    restoreForm.completion_history_id)
        ) {
            restoreOpen.value = false;
            restoreNotice.value = t(
                'The booking changed. Review its status before trying again.',
            );
        }

        if (completeOpen.value && props.booking.status !== 'active') {
            completeOpen.value = false;
        }
    },
);

const datesForm = useForm({
    starts_on: props.booking.starts_on,
    ends_on: props.booking.ends_on,
    pickup_time: props.booking.pickup_time ?? '',
    return_time: props.booking.return_time ?? '',
    rental_policy_override: false,
    rental_policy_override_reason: '',
});
const priceForm = useForm({
    manual_total: currentPrice.value?.final_total ?? 0,
    reason: '',
});
const recalculateForm = useForm({});
const noteForm = useForm({
    admin_note: props.booking.admin_note ?? '',
});
const cancelForm = useForm({ reason: '' });
const noShowForm = useForm({ reason: '' });
const documentForm = useForm<{ document: File | null; type: string }>({
    document: null,
    type: 'passport',
});

const dateQuote = ref<PriceQuote | null>(null);
const dateAvailable = ref<boolean | null>(null);
type DateConflict = {
    type: string;
    booking_public_id: string | null;
    customer_name: string | null;
    status: BookingStatus | null;
    label: string | null;
    starts_at: string | null;
    ends_at: string | null;
};
const dateConflicts = ref<DateConflict[]>([]);

function conflictMoment(value: string | null): string {
    return value
        ? `${formatDate(value.slice(0, 10))} ${value.slice(11, 16)}`
        : '';
}
const dateQuoteError = ref('');
const dateQuoteLoading = ref(false);
let quoteTimer: ReturnType<typeof setTimeout> | undefined;
let quoteRequest: AbortController | undefined;

function domainError(errors: object, key: string): string | undefined {
    return (errors as Record<string, string | undefined>)[key];
}

watch(
    () => [
        datesForm.starts_on,
        datesForm.ends_on,
        datesForm.pickup_time,
        datesForm.return_time,
        datesOpen.value,
    ],
    () => {
        clearTimeout(quoteTimer);
        quoteRequest?.abort();
        dateQuote.value = null;
        dateAvailable.value = null;
        dateConflicts.value = [];
        dateQuoteError.value = '';

        if (!datesOpen.value || !datesForm.starts_on || !datesForm.ends_on) {
            return;
        }

        quoteTimer = setTimeout(loadDateQuote, 250);
    },
);

onBeforeUnmount(() => {
    clearTimeout(quoteTimer);
    quoteRequest?.abort();
});

async function loadDateQuote(): Promise<void> {
    quoteRequest?.abort();
    const request = new AbortController();
    quoteRequest = request;
    dateQuoteLoading.value = true;
    dateQuoteError.value = '';

    try {
        const params = new URLSearchParams({
            starts_on: datesForm.starts_on,
            ends_on: datesForm.ends_on,
        });

        // Check with the real hand-over times, not whole days.
        if (/^\d{2}:\d{2}/.test(datesForm.pickup_time)) {
            params.set('pickup_time', datesForm.pickup_time.slice(0, 5));
        }

        if (/^\d{2}:\d{2}/.test(datesForm.return_time)) {
            params.set('return_time', datesForm.return_time.slice(0, 5));
        }

        const response = await fetch(
            `/bookings/${props.booking.public_id}/quote?${params}`,
            {
                headers: { Accept: 'application/json' },
                signal: request.signal,
            },
        );
        const payload = await response.json();

        if (!response.ok) {
            dateQuoteError.value = t(
                payload.error?.message || 'Price could not be calculated.',
            );

            return;
        }

        dateQuote.value = payload.quote;
        dateAvailable.value = payload.available;
        dateConflicts.value = payload.conflicts ?? [];
    } catch (error) {
        if ((error as Error).name !== 'AbortError') {
            dateQuoteError.value = t(
                'Price preview is temporarily unavailable.',
            );
        }
    } finally {
        if (quoteRequest === request) {
            dateQuoteLoading.value = false;
        }
    }
}

function runAction(action: 'approve' | 'activate'): void {
    actionForm.post(
        withReturnTo(`/bookings/${props.booking.public_id}/${action}`),
        {
            preserveScroll: true,
        },
    );
}

function updateDates(): void {
    datesForm.rental_policy_override_reason =
        datesForm.rental_policy_override_reason.trim();
    datesForm.patch(
        withReturnTo(`/bookings/${props.booking.public_id}/dates`),
        {
            preserveScroll: true,
            onSuccess: () => (datesOpen.value = false),
        },
    );
}

/** The booking whose price the dialog sets: this one, or one bike of a swap. */
const priceTarget = ref<{
    public_id: string;
    vehicle_name: string | null;
    total_days: number | null;
    currency: string;
} | null>(null);

function openPrice(
    piece?: NonNullable<BookingDetail['swap_chain']>['bookings'][number],
): void {
    priceTarget.value =
        piece && !piece.current
            ? {
                  public_id: piece.public_id,
                  vehicle_name: piece.vehicle_name,
                  total_days: piece.total_days,
                  currency: piece.currency ?? 'THB',
              }
            : piece
              ? {
                    public_id: props.booking.public_id,
                    vehicle_name: piece.vehicle_name,
                    total_days: currentPrice.value?.total_days ?? null,
                    currency: currentPrice.value?.currency ?? 'THB',
                }
              : null;
    priceForm.manual_total =
        piece && !piece.current
            ? (piece.final_total ?? 0)
            : (currentPrice.value?.final_total ?? 0);
    priceForm.reason = '';
    priceForm.clearErrors();
    priceOpen.value = true;
}

function updatePrice(): void {
    priceForm.post(
        withReturnTo(
            priceTarget.value &&
                priceTarget.value.public_id !== props.booking.public_id
                ? `/bookings/${priceTarget.value.public_id}/price-overrides?from_booking=${props.booking.public_id}`
                : `/bookings/${props.booking.public_id}/price-overrides`,
        ),
        {
            preserveScroll: true,
            onSuccess: () => {
                priceOpen.value = false;
                priceForm.reason = '';
            },
        },
    );
}

function recalculatePrice(): void {
    recalculateForm.post(
        withReturnTo(
            `/bookings/${props.booking.public_id}/price-recalculations`,
        ),
        {
            preserveScroll: true,
            onSuccess: () => (recalculateOpen.value = false),
        },
    );
}

function openNoteEditor(): void {
    noteForm.admin_note = props.booking.admin_note ?? '';
    noteForm.clearErrors();
    noteOpen.value = true;
}

function updateAdminNote(): void {
    noteForm.patch(
        withReturnTo(`/bookings/${props.booking.public_id}/admin-note`),
        {
            preserveScroll: true,
            onSuccess: () => (noteOpen.value = false),
        },
    );
}

function cancelBooking(): void {
    cancelForm.post(
        withReturnTo(`/bookings/${props.booking.public_id}/cancel`),
        {
            preserveScroll: true,
            onSuccess: () => (cancelOpen.value = false),
        },
    );
}

function markNoShow(): void {
    noShowForm.post(
        withReturnTo(`/bookings/${props.booking.public_id}/no-show`),
        {
            preserveScroll: true,
            onSuccess: () => (noShowOpen.value = false),
        },
    );
}

function vehicleChangeSummary(
    change: NonNullable<BookingDetail['vehicle_changes']>[number],
): string {
    const price =
        change.price_mode === 'new' ? t('New price accepted') : t('Price kept');
    const total =
        change.final_total === null
            ? ''
            : `: ${formatMoney(change.final_total)}`;

    return [change.actor_name, `${price}${total}`].filter(Boolean).join(' · ');
}

onMounted(() => {
    switch (props.initialAction) {
        case 'approve':
        case 'activate':
            if (props.booking.actions[props.initialAction]) {
                runAction(props.initialAction);
            }

            break;
        case 'complete':
            if (props.booking.actions.complete) {
                openCompletion();
            }

            break;
        case 'dates':
            datesOpen.value = props.booking.actions.change_dates;
            break;
        case 'cancel':
            cancelOpen.value = props.booking.actions.cancel;
            break;
        case 'no_show':
            noShowOpen.value = props.booking.actions.no_show;
            break;
        case 'price':
            priceOpen.value = props.booking.actions.override_price;
            break;
    }
});

function withReturnTo(path: string): string {
    if (!props.return_to) {
        return path;
    }

    return `${path}${path.includes('?') ? '&' : '?'}${new URLSearchParams({ return_to: props.return_to })}`;
}

function uploadDocument(): void {
    documentForm.post(`/bookings/${props.booking.public_id}/documents`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => documentForm.reset(),
    });
}

function deleteDocument(id: number): void {
    if (!window.confirm(t('Delete this private document?'))) {
        return;
    }

    router.delete(`/documents/${id}`, { preserveScroll: true });
}
</script>

<template>
    <Head
        v-if="!embedded"
        :title="`Booking ${shortBookingId(booking.public_id)}`"
    />

    <div class="flex min-w-0 flex-1 flex-col">
        <header class="border-b px-4 py-5 sm:px-6 lg:px-8">
            <div
                class="flex flex-col gap-4 xl:flex-row xl:items-center xl:justify-between"
            >
                <div class="flex min-w-0 items-center gap-3">
                    <Button
                        v-if="!embedded"
                        as-child
                        variant="ghost"
                        size="icon"
                        :title="
                            t(
                                return_to
                                    ? 'Back to timeline'
                                    : 'Back to bookings',
                            )
                        "
                    >
                        <Link :href="backHref"
                            ><ArrowLeft /><span class="sr-only">{{
                                t('Back')
                            }}</span></Link
                        >
                    </Button>
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <h1 class="font-mono text-xl font-semibold">
                                #{{ shortBookingId(booking.public_id) }}
                            </h1>
                            <BookingStatusBadge
                                :status="booking.status"
                                :color="
                                    statusColors?.[
                                        booking.status as TimelineOccupancyStatus
                                    ]
                                "
                            />
                        </div>
                        <p class="mt-1 truncate text-sm text-muted-foreground">
                            {{ booking.customer.name }} ·
                            {{ booking.vehicle.name }}
                        </p>
                        <p
                            v-if="booking.reoffers?.replaces"
                            class="mt-1 text-xs text-muted-foreground"
                            data-reoffer-replaces
                        >
                            {{ t('Offered instead of the closed request') }}
                            <Link
                                :href="`/bookings/${booking.reoffers.replaces.public_id}`"
                                class="font-mono underline underline-offset-2"
                                >#{{
                                    shortBookingId(
                                        booking.reoffers.replaces.public_id,
                                    )
                                }}</Link
                            >
                            · {{ booking.reoffers.replaces.vehicle_name }}
                        </p>
                        <p
                            v-for="offer in booking.reoffers?.offered ?? []"
                            :key="offer.public_id"
                            class="mt-1 text-xs text-muted-foreground"
                            data-reoffer-offered
                        >
                            {{ t('New request offered') }}
                            <Link
                                :href="`/bookings/${offer.public_id}`"
                                class="font-mono underline underline-offset-2"
                                >#{{ shortBookingId(offer.public_id) }}</Link
                            >
                            · {{ offer.vehicle_name }}
                            <template v-if="offer.created_at">
                                ·
                                {{ formatDateTime(offer.created_at) }}</template
                            >
                        </p>
                    </div>
                </div>

                <div class="flex flex-wrap gap-2">
                    <Button
                        v-if="!embedded"
                        type="button"
                        :variant="arrangingPanels ? 'default' : 'outline'"
                        :aria-pressed="arrangingPanels"
                        data-arrange-booking-panels
                        @click="arrangingPanels = !arrangingPanels"
                    >
                        <ArrowUpDown />{{
                            arrangingPanels ? t('Done') : t('Arrange panels')
                        }}
                    </Button>
                    <Button
                        v-if="arrangingPanels && !embedded"
                        type="button"
                        variant="ghost"
                        @click="resetBookingPanels"
                    >
                        {{ t('Default order') }}
                    </Button>
                    <Button
                        v-if="booking.actions.approve"
                        :disabled="actionForm.processing"
                        @click="runAction('approve')"
                    >
                        <Check />{{ t('Approve') }}
                    </Button>
                    <BookingOfferLink
                        v-if="booking.actions.offer_link"
                        :booking="booking"
                    />
                    <BookingVehicleChange
                        v-if="booking.actions.reoffer"
                        mode="reoffer"
                        :booking="booking"
                        :submit-url="`/bookings/${booking.public_id}/reoffer`"
                    />
                    <Button
                        v-if="booking.actions.activate"
                        :disabled="actionForm.processing"
                        @click="runAction('activate')"
                    >
                        <Play />{{ t('Start rental') }}
                    </Button>
                    <Button
                        v-if="booking.actions.complete"
                        :disabled="actionForm.processing"
                        @click="openCompletion"
                    >
                        <SquareCheckBig />{{ t('Complete') }}
                    </Button>
                    <Button
                        v-if="booking.actions.restore_completion"
                        variant="outline"
                        data-restore-completion-action
                        @click="openRestoreCompletion"
                        ><RefreshCw />{{ t('Restore active rental') }}</Button
                    >
                    <Button
                        v-if="booking.actions.change_dates"
                        variant="outline"
                        @click="datesOpen = true"
                    >
                        <CalendarRange />{{ t('Dates') }}
                    </Button>
                    <BookingVehicleChange
                        v-if="booking.actions.change_vehicle"
                        :booking="booking"
                        :submit-url="
                            withReturnTo(
                                `/bookings/${booking.public_id}/vehicle`,
                            )
                        "
                    />
                    <BookingSwapVehicle
                        v-if="booking.actions.swap_vehicle"
                        :booking="booking"
                        :submit-url="
                            withReturnTo(`/bookings/${booking.public_id}/swap`)
                        "
                    />
                    <BookingAddVehicle
                        v-if="booking.actions.add_vehicle"
                        :booking="booking"
                        :submit-url="
                            withReturnTo(
                                `/bookings/${booking.public_id}/group-vehicles`,
                            )
                        "
                    />
                    <Button
                        v-if="booking.actions.recalculate_price"
                        variant="outline"
                        @click="recalculateOpen = true"
                    >
                        <RefreshCw />{{ t('Recalculate') }}
                    </Button>
                    <Button
                        v-if="booking.actions.override_price"
                        variant="outline"
                        @click="openPrice()"
                    >
                        <Banknote />{{ t('Price') }}
                    </Button>
                    <Button
                        v-if="booking.actions.no_show"
                        variant="outline"
                        @click="noShowOpen = true"
                    >
                        <Flag />{{ t('No-show') }}
                    </Button>
                    <Button
                        v-if="booking.actions.cancel"
                        variant="destructive"
                        @click="cancelOpen = true"
                    >
                        <XCircle />{{ t('Cancel') }}
                    </Button>
                </div>
            </div>
            <p
                v-if="restoreNotice"
                role="alert"
                class="mt-3 text-sm text-destructive"
            >
                {{ restoreNotice }}
            </p>
            <p
                v-if="domainError(actionForm.errors, 'action')"
                class="mt-4 text-sm text-destructive"
            >
                {{ domainError(actionForm.errors, 'action') }}
            </p>
        </header>
        <BookingSwapChain
            v-if="booking.swap_chain"
            :chain="booking.swap_chain"
            :can-edit-price="booking.actions.override_price === true"
            @edit-price="openPrice"
        />
        <BookingGroupPanel
            v-if="booking.group"
            :group="booking.group"
            :can-approve="booking.actions.approve_group === true"
            :approve-url="
                withReturnTo(`/bookings/${booking.public_id}/group-approve`)
            "
        />
        <section
            v-if="booking.status === 'completed'"
            data-completed-booking-notice
            role="status"
            class="flex flex-wrap items-start justify-between gap-3 border-b bg-slate-50 px-4 py-4 text-sm sm:px-6 lg:px-8 dark:bg-slate-900"
        >
            <div>
                <p class="font-semibold">
                    {{
                        t(
                            'Rental completed. This booking no longer reserves the vehicle.',
                        )
                    }}
                </p>
                <p class="mt-1 text-muted-foreground">
                    {{
                        t(
                            'This booking is saved in history. Dates, payments and the saved price stay unchanged.',
                        )
                    }}
                </p>
                <p
                    v-if="booking.completed_at"
                    class="mt-1 text-muted-foreground"
                >
                    {{ t('Completed at') }}:
                    {{ formatDateTime(booking.completed_at) }}
                </p>
                <BookingReturnTime
                    v-if="booking.completed_at"
                    :key="booking.completed_at"
                    :completed-at="booking.completed_at"
                    :url="
                        withReturnTo(
                            `/bookings/${booking.public_id}/returned-at`,
                        )
                    "
                />
                <p v-if="booking.actions.restore_completion" class="mt-2">
                    {{
                        t(
                            'Completed by mistake? Restore the active rental using the button above.',
                        )
                    }}
                </p>
            </div>
            <Link
                href="/bookings?scope=archive&status=completed"
                data-completed-history-link
                class="rounded-sm font-medium underline underline-offset-4 transition-colors duration-350 hover:text-primary focus-visible:outline-2 focus-visible:outline-ring motion-reduce:transition-none"
                >{{ t('Completed rentals') }}</Link
            >
        </section>
        <div v-if="booking.actions.extend" class="px-4 py-3 sm:px-6 lg:px-8">
            <BookingExtension :booking="booking" />
        </div>

        <div class="grid min-w-0 xl:grid-cols-[minmax(0,1fr)_340px]">
            <main class="flex min-w-0 flex-col">
                <div
                    class="booking-panel px-4 pt-6 sm:px-6 lg:px-8"
                    :style="bookingPanelStyle('main', 'photos')"
                >
                    <div v-if="arrangingPanels" class="booking-panel-move pb-3">
                        <PanelMoveButtons
                            :can-up="canMoveBookingPanel('main', 'photos', -1)"
                            :can-down="canMoveBookingPanel('main', 'photos', 1)"
                            @up="moveBookingPanel('main', 'photos', -1)"
                            @down="moveBookingPanel('main', 'photos', 1)"
                        />
                    </div>
                    <BookingVehiclePhotos
                        :photos="
                            booking.vehicle_photos ??
                            (booking.vehicle_photo_url
                                ? [
                                      {
                                          id: 0,
                                          url: booking.vehicle_photo_url,
                                          alt: booking.vehicle.name,
                                      },
                                  ]
                                : [])
                        "
                    />
                </div>
                <div
                    class="booking-panel px-4 pt-4 sm:px-6 lg:px-8"
                    :style="bookingPanelStyle('main', 'calendar')"
                >
                    <div v-if="arrangingPanels" class="booking-panel-move pb-3">
                        <PanelMoveButtons
                            :can-up="
                                canMoveBookingPanel('main', 'calendar', -1)
                            "
                            :can-down="
                                canMoveBookingPanel('main', 'calendar', 1)
                            "
                            @up="moveBookingPanel('main', 'calendar', -1)"
                            @down="moveBookingPanel('main', 'calendar', 1)"
                        />
                    </div>
                    <BookingVehicleCalendar
                        :calendar="booking.vehicle_calendar ?? null"
                    />
                </div>
                <div
                    class="booking-panel"
                    :style="bookingPanelStyle('main', 'contacts')"
                >
                    <div
                        v-if="arrangingPanels"
                        class="booking-panel-move px-4 pt-4 sm:px-6 lg:px-8"
                    >
                        <PanelMoveButtons
                            :can-up="
                                canMoveBookingPanel('main', 'contacts', -1)
                            "
                            :can-down="
                                canMoveBookingPanel('main', 'contacts', 1)
                            "
                            @up="moveBookingPanel('main', 'contacts', -1)"
                            @down="moveBookingPanel('main', 'contacts', 1)"
                        />
                    </div>
                    <BookingDetailsEditor
                        :booking="booking"
                        :return-to="return_to"
                    />
                </div>
                <section
                    class="booking-panel px-4 py-6 sm:px-6 lg:px-8"
                    :style="bookingPanelStyle('main', 'details')"
                    aria-labelledby="rental-details-heading"
                >
                    <div v-if="arrangingPanels" class="booking-panel-move pb-3">
                        <PanelMoveButtons
                            :can-up="canMoveBookingPanel('main', 'details', -1)"
                            :can-down="
                                canMoveBookingPanel('main', 'details', 1)
                            "
                            @up="moveBookingPanel('main', 'details', -1)"
                            @down="moveBookingPanel('main', 'details', 1)"
                        />
                    </div>
                    <div class="mb-5 flex items-center gap-2">
                        <ClipboardList class="size-5 text-muted-foreground" />
                        <h2 id="rental-details-heading" class="font-semibold">
                            {{ t('Rental details') }}
                        </h2>
                    </div>
                    <dl
                        class="grid gap-x-8 gap-y-5 sm:grid-cols-2 lg:grid-cols-3"
                    >
                        <div>
                            <dt class="text-xs text-muted-foreground">
                                {{ t('Vehicle') }}
                            </dt>
                            <dd class="mt-1 font-medium">
                                {{ booking.vehicle.name }}
                            </dd>
                            <dd
                                class="text-sm text-muted-foreground capitalize"
                            >
                                {{ t(booking.vehicle.type)
                                }}<span v-if="booking.vehicle.inventory_code">
                                    · {{ booking.vehicle.inventory_code }}</span
                                >
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs text-muted-foreground">
                                {{ t('Rental period') }}
                            </dt>
                            <dd class="mt-1 font-medium">
                                {{ formatDate(booking.starts_on) }} –
                                {{ formatDate(booking.ends_on) }}
                            </dd>
                            <dd
                                v-if="!currentPrice"
                                class="text-sm text-muted-foreground"
                            >
                                {{
                                    t('Days count', {
                                        count: booking.total_days,
                                    })
                                }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs text-muted-foreground">
                                {{ t('Time') }}
                            </dt>
                            <dd class="mt-1 font-medium">
                                {{ booking.pickup_time || t('Not set')
                                }}<span v-if="booking.return_time">
                                    – {{ booking.return_time }}</span
                                >
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs text-muted-foreground">
                                {{ t('Source') }}
                            </dt>
                            <dd class="mt-1 font-medium">
                                {{ t(bookingSourceLabels[booking.source]) }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs text-muted-foreground">
                                {{ t('Helmets') }}
                            </dt>
                            <dd class="mt-1 font-medium">
                                {{ booking.options.helmets_quantity }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs text-muted-foreground">
                                {{ t('Delivery') }}
                            </dt>
                            <dd
                                v-if="booking.options.delivery_required"
                                class="mt-1 font-medium"
                            >
                                {{ t('Required') }}
                            </dd>
                            <dd
                                v-if="booking.options.delivery_address"
                                class="text-sm text-muted-foreground"
                            >
                                {{ booking.options.delivery_address }}
                            </dd>
                            <dd>
                                <BookingDeliveryFees
                                    :booking="booking"
                                    :return-to="return_to"
                                />
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs text-muted-foreground">
                                {{ t('Rental terms') }}
                            </dt>
                            <dd class="mt-1 font-medium">
                                {{
                                    booking.terms?.version || t('Not recorded')
                                }}
                            </dd>
                            <dd
                                v-if="booking.terms?.accepted_at"
                                class="text-sm text-muted-foreground"
                            >
                                {{ t('Accepted') }}
                                {{ formatDateTime(booking.terms.accepted_at) }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs text-muted-foreground">
                                {{ t('Created') }}
                            </dt>
                            <dd class="mt-1 font-medium">
                                {{ formatDateTime(booking.created_at) }}
                            </dd>
                            <dd
                                v-if="booking.created_by_admin"
                                class="text-sm text-muted-foreground"
                            >
                                {{ t('by') }}
                                {{ booking.created_by_admin.name }}
                            </dd>
                            <dd
                                v-else-if="booking.created_by"
                                class="text-sm text-muted-foreground"
                                data-booking-created-by
                            >
                                {{ t('by') }}
                                {{
                                    booking.created_by.name ||
                                    t(
                                        createdByKinds[
                                            booking.created_by.kind
                                        ] ?? 'unknown',
                                    )
                                }}<template v-if="booking.created_by.name">
                                    ·
                                    {{
                                        t(
                                            createdByKinds[
                                                booking.created_by.kind
                                            ] ?? booking.created_by.kind,
                                        )
                                    }}</template
                                >
                            </dd>
                        </div>
                        <div v-if="booking.pending_expires_at">
                            <dt class="text-xs text-muted-foreground">
                                {{ t('Pending expires') }}
                            </dt>
                            <dd class="mt-1 font-medium">
                                {{ formatDateTime(booking.pending_expires_at) }}
                            </dd>
                        </div>
                    </dl>
                </section>

                <section
                    class="booking-panel px-4 py-6 sm:px-6 lg:px-8"
                    :style="bookingPanelStyle('main', 'price')"
                    aria-labelledby="price-details-heading"
                >
                    <div v-if="arrangingPanels" class="booking-panel-move pb-3">
                        <PanelMoveButtons
                            :can-up="canMoveBookingPanel('main', 'price', -1)"
                            :can-down="canMoveBookingPanel('main', 'price', 1)"
                            @up="moveBookingPanel('main', 'price', -1)"
                            @down="moveBookingPanel('main', 'price', 1)"
                        />
                    </div>
                    <div class="mb-5 flex items-center justify-between gap-4">
                        <div class="flex items-center gap-2">
                            <Banknote class="size-5 text-muted-foreground" />
                            <h2
                                id="price-details-heading"
                                class="font-semibold"
                            >
                                {{ t('Price') }}
                            </h2>
                        </div>
                        <span
                            v-if="currentPrice"
                            class="text-xs text-muted-foreground"
                            >{{ t('Version') }} {{ currentPrice.version }}</span
                        >
                    </div>
                    <div
                        v-if="currentPrice"
                        class="space-y-5"
                        data-booking-price-summary
                    >
                        <div class="grid gap-4 sm:grid-cols-2">
                            <div>
                                <p class="text-xs text-muted-foreground">
                                    {{
                                        currentPrice.pricing_source ===
                                        'extension'
                                            ? t(
                                                  'Original automatic calculation (before extensions)',
                                              )
                                            : t('Calculated')
                                    }}
                                </p>
                                <p
                                    class="mt-1 text-lg font-medium tabular-nums"
                                >
                                    {{
                                        formatMoney(
                                            currentPrice.calculated_total,
                                            currentPrice.currency,
                                        )
                                    }}
                                </p>
                            </div>
                            <div>
                                <p class="text-xs text-muted-foreground">
                                    {{ t('Final total') }}
                                </p>
                                <p
                                    class="mt-1 text-2xl font-semibold tabular-nums"
                                >
                                    {{
                                        formatMoney(
                                            currentPrice.final_total,
                                            currentPrice.currency,
                                        )
                                    }}
                                </p>
                                <p
                                    v-if="
                                        currentPrice.pricing_source ===
                                        'manual_override'
                                    "
                                    class="text-sm text-amber-700"
                                >
                                    {{ t('Manual adjustment') }}
                                </p>
                            </div>
                        </div>
                        <BookingIncidentEditor
                            :booking="booking"
                            :return-to="return_to"
                        />
                        <BookingDailyAverage
                            :total="currentPrice.final_total"
                            :days="currentPrice.total_days"
                            :currency="currentPrice.currency"
                        />
                        <BookingExtensionHistory
                            :items="
                                booking.extensions ??
                                (currentPrice.extension
                                    ? [currentPrice.extension]
                                    : [])
                            "
                        />
                        <details
                            v-if="currentPrice.pricing_source === 'extension'"
                            class="text-sm"
                        >
                            <summary class="cursor-pointer font-medium">
                                {{
                                    t(
                                        'Original automatic calculation (before extensions)',
                                    )
                                }}
                            </summary>
                            <p class="mt-2 text-muted-foreground">
                                {{
                                    t(
                                        'This retained calculation describes the original rental, not the extended period or new final total.',
                                    )
                                }}
                            </p>
                            <PriceBreakdown
                                :items="currentPrice.breakdown"
                                :currency="currentPrice.currency"
                            />
                        </details>
                        <PriceBreakdown
                            v-else
                            :items="currentPrice.breakdown"
                            :currency="currentPrice.currency"
                        />
                        <div
                            v-if="currentPrice.override_reason"
                            class="border-l-2 border-amber-400 pl-3 text-sm"
                        >
                            <p class="font-medium">
                                {{ t('Adjustment reason') }}
                            </p>
                            <p class="mt-1 text-muted-foreground">
                                {{ currentPrice.override_reason }}
                            </p>
                        </div>
                        <details
                            v-if="booking.price_snapshots.length > 1"
                            class="text-sm"
                        >
                            <summary class="cursor-pointer font-medium">
                                {{ t('Previous price versions') }} ({{
                                    booking.price_snapshots.length - 1
                                }})
                            </summary>
                            <div class="mt-3 divide-y rounded-md border">
                                <div
                                    v-for="snapshot in booking.price_snapshots.slice(
                                        1,
                                    )"
                                    :key="snapshot.version"
                                    class="flex items-center justify-between gap-3 px-3 py-2"
                                >
                                    <span
                                        >{{ t('Version') }}
                                        {{ snapshot.version }} ·
                                        {{
                                            formatDateTime(
                                                snapshot.calculated_at,
                                            )
                                        }}</span
                                    >
                                    <span class="font-medium tabular-nums">{{
                                        formatMoney(
                                            snapshot.final_total,
                                            snapshot.currency,
                                        )
                                    }}</span>
                                </div>
                            </div>
                        </details>
                    </div>
                    <p v-else class="text-sm text-muted-foreground">
                        {{ t('No price snapshot.') }}
                    </p>
                </section>

                <section
                    class="booking-panel px-4 py-6 sm:px-6 lg:px-8"
                    :style="bookingPanelStyle('main', 'history')"
                    aria-labelledby="history-heading"
                >
                    <div v-if="arrangingPanels" class="booking-panel-move pb-3">
                        <PanelMoveButtons
                            :can-up="canMoveBookingPanel('main', 'history', -1)"
                            :can-down="
                                canMoveBookingPanel('main', 'history', 1)
                            "
                            @up="moveBookingPanel('main', 'history', -1)"
                            @down="moveBookingPanel('main', 'history', 1)"
                        />
                    </div>
                    <div class="mb-5 flex items-center gap-2">
                        <History class="size-5 text-muted-foreground" />
                        <h2 id="history-heading" class="font-semibold">
                            {{ t('Status history') }}
                        </h2>
                    </div>
                    <ol class="space-y-4">
                        <li
                            v-for="item in booking.status_history"
                            :key="item.id"
                            class="grid grid-cols-[12px_minmax(0,1fr)] gap-3"
                        >
                            <span
                                class="mt-1.5 size-2 rounded-full bg-foreground"
                            />
                            <div class="min-w-0 border-b pb-4 last:border-b-0">
                                <div
                                    class="flex flex-wrap items-center justify-between gap-2"
                                >
                                    <p class="font-medium">
                                        {{
                                            item.from_status
                                                ? `${bookingStatusLabels[item.from_status]} → `
                                                : ''
                                        }}{{
                                            bookingStatusLabels[item.to_status]
                                        }}
                                    </p>
                                    <time
                                        class="text-xs text-muted-foreground"
                                        >{{
                                            formatDateTime(item.created_at)
                                        }}</time
                                    >
                                </div>
                                <p class="mt-1 text-sm text-muted-foreground">
                                    {{ item.actor_name || item.actor_type }}
                                </p>
                                <p v-if="item.reason" class="mt-2 text-sm">
                                    {{ item.reason }}
                                </p>
                            </div>
                        </li>
                    </ol>
                    <BookingChangeLog :entries="booking.change_log ?? []" />
                    <div
                        v-if="booking.vehicle_changes?.length"
                        class="mt-6"
                        data-vehicle-changes
                    >
                        <h3 class="mb-3 text-sm font-semibold">
                            {{ t('Vehicle changes') }}
                        </h3>
                        <ol class="space-y-3">
                            <li
                                v-for="change in booking.vehicle_changes"
                                :key="change.id"
                                class="border-b pb-3 text-sm last:border-b-0"
                            >
                                <div
                                    class="flex flex-wrap items-center justify-between gap-2"
                                >
                                    <p class="font-medium">
                                        {{ change.from }} → {{ change.to }}
                                    </p>
                                    <time
                                        class="text-xs text-muted-foreground"
                                        >{{
                                            formatDateTime(change.created_at)
                                        }}</time
                                    >
                                </div>
                                <p class="mt-1 text-muted-foreground">
                                    {{ vehicleChangeSummary(change) }}
                                </p>
                            </li>
                        </ol>
                    </div>
                </section>
            </main>

            <aside
                class="flex flex-col border-t bg-muted/15 xl:border-t-0 xl:border-l"
            >
                <section
                    class="booking-panel border-b px-4 py-6 sm:px-6"
                    style="order: 0"
                >
                    <BookingShareCard
                        :booking="booking"
                        :whatsapp-url="booking.share_whatsapp_url ?? null"
                        :telegram-url="booking.share_telegram_url ?? null"
                        :maps-url="booking.share_maps_url ?? null"
                    />
                </section>
                <section
                    class="booking-panel px-4 py-6 sm:px-6"
                    :style="bookingPanelStyle('aside', 'customer')"
                    aria-labelledby="customer-heading"
                >
                    <div v-if="arrangingPanels" class="booking-panel-move pb-3">
                        <PanelMoveButtons
                            :can-up="
                                canMoveBookingPanel('aside', 'customer', -1)
                            "
                            :can-down="
                                canMoveBookingPanel('aside', 'customer', 1)
                            "
                            @up="moveBookingPanel('aside', 'customer', -1)"
                            @down="moveBookingPanel('aside', 'customer', 1)"
                        />
                    </div>
                    <div class="mb-4 flex items-center gap-2">
                        <UserRound class="size-5 text-muted-foreground" />
                        <h2 id="customer-heading" class="font-semibold">
                            {{ t('Customer') }}
                        </h2>
                    </div>
                    <Link
                        :href="`/customers/${booking.customer.id}`"
                        class="font-medium hover:underline"
                        >{{ booking.customer.name }}</Link
                    >
                    <BookingContacts
                        class="mt-3"
                        :customer="booking.customer"
                    />
                </section>

                <section
                    class="booking-panel px-4 py-6 sm:px-6"
                    :style="bookingPanelStyle('aside', 'notes')"
                    aria-labelledby="notes-heading"
                >
                    <div v-if="arrangingPanels" class="booking-panel-move pb-3">
                        <PanelMoveButtons
                            :can-up="canMoveBookingPanel('aside', 'notes', -1)"
                            :can-down="canMoveBookingPanel('aside', 'notes', 1)"
                            @up="moveBookingPanel('aside', 'notes', -1)"
                            @down="moveBookingPanel('aside', 'notes', 1)"
                        />
                    </div>
                    <div class="mb-4 flex items-center justify-between gap-3">
                        <div class="flex items-center gap-2">
                            <MessageSquareText
                                class="size-5 text-muted-foreground"
                            />
                            <h2 id="notes-heading" class="font-semibold">
                                {{ t('Notes') }}
                            </h2>
                        </div>
                        <Button
                            v-if="booking.actions.edit_note"
                            type="button"
                            variant="ghost"
                            size="icon-sm"
                            :title="t('Edit internal note')"
                            @click="openNoteEditor"
                        >
                            <Pencil />
                            <span class="sr-only">{{
                                t('Edit internal note')
                            }}</span>
                        </Button>
                    </div>
                    <dl class="space-y-4 text-sm">
                        <div v-if="booking.client_comment">
                            <dt class="text-xs text-muted-foreground">
                                {{ t('Customer') }}
                            </dt>
                            <dd class="mt-1 whitespace-pre-wrap">
                                {{ booking.client_comment }}
                            </dd>
                        </div>
                        <div v-if="booking.admin_note">
                            <dt class="text-xs text-muted-foreground">
                                {{ t('Internal') }}
                            </dt>
                            <dd class="mt-1 whitespace-pre-wrap">
                                {{ booking.admin_note }}
                            </dd>
                        </div>
                        <div v-if="booking.deposit_note">
                            <dt class="text-xs text-muted-foreground">
                                {{ t('Payment / deposit') }}
                            </dt>
                            <dd class="mt-1 whitespace-pre-wrap">
                                {{ booking.deposit_note }}
                            </dd>
                        </div>
                        <div
                            v-if="
                                booking.cancellation_reason ||
                                booking.no_show_reason
                            "
                        >
                            <dt class="text-xs text-muted-foreground">
                                {{ t('Closure reason') }}
                            </dt>
                            <dd class="mt-1 whitespace-pre-wrap">
                                {{
                                    booking.cancellation_reason ||
                                    booking.no_show_reason
                                }}
                            </dd>
                        </div>
                        <p
                            v-if="
                                !booking.client_comment &&
                                !booking.admin_note &&
                                !booking.deposit_note
                            "
                            class="text-muted-foreground"
                        >
                            {{ t('No notes.') }}
                        </p>
                    </dl>
                </section>

                <section
                    class="booking-panel px-4 py-6 sm:px-6"
                    :style="bookingPanelStyle('aside', 'documents')"
                    aria-labelledby="documents-heading"
                >
                    <div v-if="arrangingPanels" class="booking-panel-move pb-3">
                        <PanelMoveButtons
                            :can-up="
                                canMoveBookingPanel('aside', 'documents', -1)
                            "
                            :can-down="
                                canMoveBookingPanel('aside', 'documents', 1)
                            "
                            @up="moveBookingPanel('aside', 'documents', -1)"
                            @down="moveBookingPanel('aside', 'documents', 1)"
                        />
                    </div>
                    <div class="mb-4 flex items-center gap-2">
                        <FileText class="size-5 text-muted-foreground" />
                        <h2 id="documents-heading" class="font-semibold">
                            {{ t('Documents') }}
                        </h2>
                    </div>
                    <form class="space-y-3" @submit.prevent="uploadDocument">
                        <AdminSelect
                            v-model="documentForm.type"
                            :aria-label="t('Document type')"
                            :options="[
                                { value: 'passport', label: t('Passport') },
                                {
                                    value: 'driver_license',
                                    label: t('Driver license'),
                                },
                                { value: 'photo', label: t('Photo') },
                                { value: 'other', label: t('Other') },
                            ]"
                        />
                        <FileDropZone
                            id="booking_document"
                            accept="application/pdf,image/jpeg,image/png,image/webp"
                            :busy="documentForm.processing"
                            :selected="documentForm.document?.name ?? null"
                            @files="documentForm.document = $event[0] ?? null"
                        />
                        <InputError :message="documentForm.errors.document" />
                        <Button
                            type="submit"
                            variant="outline"
                            class="w-full"
                            :disabled="
                                !documentForm.document ||
                                documentForm.processing
                            "
                            ><FilePlus2 />{{ t('Upload document') }}</Button
                        >
                    </form>
                    <ul
                        v-if="booking.documents.length"
                        class="mt-4 divide-y border-t text-sm"
                    >
                        <li
                            v-for="document in booking.documents"
                            :key="document.id"
                            class="flex items-center justify-between gap-2 py-2"
                        >
                            <span class="min-w-0">
                                <span class="block truncate">{{
                                    document.filename
                                }}</span>
                                <span
                                    class="block text-xs text-muted-foreground capitalize"
                                    >{{ document.type.replace('_', ' ') }}</span
                                >
                            </span>
                            <span class="flex shrink-0">
                                <Button
                                    as-child
                                    variant="ghost"
                                    size="icon-sm"
                                    :title="t('Download document')"
                                    ><a :href="document.download_url"
                                        ><Download /><span class="sr-only">{{
                                            t('Download')
                                        }}</span></a
                                    ></Button
                                >
                                <Button
                                    v-if="canDeleteRecords"
                                    type="button"
                                    variant="ghost"
                                    size="icon-sm"
                                    :title="t('Delete document')"
                                    class="text-destructive"
                                    @click="deleteDocument(document.id)"
                                    ><Trash2 /><span class="sr-only">{{
                                        t('Delete')
                                    }}</span></Button
                                >
                            </span>
                        </li>
                    </ul>
                    <p v-else class="mt-4 text-sm text-muted-foreground">
                        {{ t('No documents.') }}
                    </p>
                </section>
            </aside>
        </div>

        <Dialog v-model:open="datesOpen">
            <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{{ t('Change rental dates') }}</DialogTitle>
                    <DialogDescription>{{
                        t(
                            'Availability and price will be checked again before saving.',
                        )
                    }}</DialogDescription>
                </DialogHeader>
                <form class="space-y-5" @submit.prevent="updateDates">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <Label for="edit_starts_on">{{
                                t('Start date')
                            }}</Label
                            ><AdminDateInput
                                id="edit_starts_on"
                                v-model="datesForm.starts_on"
                                class="mt-2"
                            />
                        </div>
                        <div>
                            <Label for="edit_ends_on">{{ t('End date') }}</Label
                            ><AdminDateInput
                                id="edit_ends_on"
                                v-model="datesForm.ends_on"
                                class="mt-2"
                            />
                        </div>
                        <div>
                            <Label for="edit_pickup_time">{{
                                t('Pickup time')
                            }}</Label
                            ><Input
                                id="edit_pickup_time"
                                v-model="datesForm.pickup_time"
                                type="time"
                                class="mt-2"
                            />
                        </div>
                        <div>
                            <Label for="edit_return_time">{{
                                t('Return time')
                            }}</Label
                            ><Input
                                id="edit_return_time"
                                v-model="datesForm.return_time"
                                type="time"
                                class="mt-2"
                            />
                        </div>
                    </div>
                    <InputError
                        :message="domainError(datesForm.errors, 'dates')"
                    />
                    <RentalPolicyOverride
                        v-if="canOverrideRentalPolicy"
                        v-model:enabled="datesForm.rental_policy_override"
                        v-model:reason="datesForm.rental_policy_override_reason"
                        id="dates_policy_override"
                        :error="
                            datesForm.errors.rental_policy_override_reason ||
                            datesForm.errors.rental_policy_override
                        "
                    />
                    <div
                        v-if="dateQuoteLoading"
                        class="text-sm text-muted-foreground"
                    >
                        {{ t('Calculating…') }}
                    </div>
                    <div
                        v-else-if="dateQuoteError"
                        class="flex items-center justify-between gap-3 rounded-md border border-destructive/30 p-3 text-sm text-destructive"
                    >
                        <span class="flex gap-2">
                            <AlertTriangle class="size-4 shrink-0" />{{
                                dateQuoteError
                            }}
                        </span>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            @click="loadDateQuote"
                        >
                            <RefreshCw />{{ t('Retry') }}
                        </Button>
                    </div>
                    <div v-else-if="dateQuote" class="space-y-3">
                        <div
                            class="flex items-center justify-between border-y py-3"
                        >
                            <span
                                :class="
                                    dateAvailable
                                        ? 'text-emerald-700'
                                        : 'text-destructive'
                                "
                                >{{
                                    dateAvailable
                                        ? t('Vehicle available')
                                        : t('Dates occupied')
                                }}</span
                            >
                            <strong class="tabular-nums">{{
                                formatMoney(
                                    dateQuote.final_total,
                                    dateQuote.currency,
                                )
                            }}</strong>
                        </div>
                        <ul
                            v-if="!dateAvailable && dateConflicts.length"
                            class="space-y-1 rounded-md border border-destructive/30 bg-destructive/5 p-3 text-sm"
                            data-date-conflicts
                        >
                            <li class="font-medium">
                                {{ t('In the way on this bike') }}:
                            </li>
                            <li
                                v-for="(conflict, index) in dateConflicts"
                                :key="conflict.booking_public_id ?? index"
                                class="flex flex-wrap items-center gap-x-2"
                                data-date-conflict
                            >
                                <template v-if="conflict.booking_public_id">
                                    <Link
                                        :href="`/bookings/${conflict.booking_public_id}`"
                                        class="font-medium underline underline-offset-2"
                                        >{{
                                            conflict.customer_name ||
                                            `#${shortBookingId(conflict.booking_public_id)}`
                                        }}</Link
                                    >
                                    <BookingStatusBadge
                                        v-if="conflict.status"
                                        :status="conflict.status"
                                    />
                                </template>
                                <span v-else class="font-medium">{{
                                    conflict.label || t('Maintenance')
                                }}</span>
                                <span class="text-muted-foreground tabular-nums"
                                    >{{ conflictMoment(conflict.starts_at) }} —
                                    {{ conflictMoment(conflict.ends_at) }}</span
                                >
                            </li>
                        </ul>
                        <BookingDailyAverage
                            :total="dateQuote.final_total"
                            :days="dateQuote.total_days"
                            :currency="dateQuote.currency"
                        />
                        <PriceBreakdown
                            :items="dateQuote.breakdown"
                            :currency="dateQuote.currency"
                        />
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            @click="datesOpen = false"
                            >{{ t('Close') }}</Button
                        >
                        <Button
                            type="submit"
                            :disabled="
                                datesForm.processing || dateAvailable === false
                            "
                            ><Save />{{ t('Save dates') }}</Button
                        >
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="priceOpen">
            <DialogContent viewport-scroll>
                <DialogHeader>
                    <DialogTitle>{{ t('Set final price') }}</DialogTitle>
                    <DialogDescription
                        ><template v-if="priceTarget?.vehicle_name"
                            >{{ priceTarget.vehicle_name }}.
                        </template>
                        {{
                            t('The automatic calculation remains in history.')
                        }}</DialogDescription
                    >
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="updatePrice">
                    <div>
                        <Label for="manual_total">{{
                            t('Final total, THB')
                        }}</Label
                        ><Input
                            id="manual_total"
                            v-model="priceForm.manual_total"
                            type="number"
                            min="0"
                            step="1"
                            inputmode="numeric"
                            class="mt-2"
                        /><InputError
                            class="mt-1"
                            :message="priceForm.errors.manual_total"
                        />
                    </div>
                    <div>
                        <Label for="price_reason">{{ t('Reason') }}</Label
                        ><textarea
                            id="price_reason"
                            v-model="priceForm.reason"
                            class="admin-textarea mt-2"
                            rows="4"
                        /><InputError
                            class="mt-1"
                            :message="
                                priceForm.errors.reason ||
                                domainError(priceForm.errors, 'price')
                            "
                        />
                    </div>
                    <BookingDailyAverage
                        :total="priceForm.manual_total"
                        :days="
                            priceTarget?.total_days ??
                            currentPrice?.total_days ??
                            booking.total_days
                        "
                        :currency="
                            priceTarget?.currency ??
                            currentPrice?.currency ??
                            'THB'
                        "
                    />
                    <DialogFooter
                        ><Button
                            type="button"
                            variant="outline"
                            @click="priceOpen = false"
                            >{{ t('Close') }}</Button
                        ><Button type="submit" :disabled="priceForm.processing"
                            ><Save />{{ t('Save price') }}</Button
                        ></DialogFooter
                    >
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="recalculateOpen">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{{ t('Recalculate price') }}</DialogTitle>
                    <DialogDescription>
                        {{
                            t(
                                'A new automatic price version will be created from the current dates and tariffs. Any manual final price will remain in history but will no longer be current.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>
                <InputError
                    :message="domainError(recalculateForm.errors, 'price')"
                />
                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        @click="recalculateOpen = false"
                        >{{ t('Keep current price') }}</Button
                    >
                    <Button
                        type="button"
                        :disabled="recalculateForm.processing"
                        @click="recalculatePrice"
                    >
                        <RefreshCw />{{ t('Recalculate') }}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="noteOpen">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{{ t('Internal note') }}</DialogTitle>
                    <DialogDescription>
                        {{ t('This note is visible to administrators only.') }}
                    </DialogDescription>
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="updateAdminNote">
                    <div>
                        <Label for="admin_note">{{ t('Note') }}</Label>
                        <textarea
                            id="admin_note"
                            v-model="noteForm.admin_note"
                            class="admin-textarea mt-2"
                            rows="6"
                            maxlength="5000"
                        />
                        <InputError
                            class="mt-1"
                            :message="noteForm.errors.admin_note"
                        />
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            @click="noteOpen = false"
                            >{{ t('Cancel') }}</Button
                        >
                        <Button type="submit" :disabled="noteForm.processing">
                            <Save />{{ t('Save note') }}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="cancelOpen">
            <DialogContent>
                <DialogHeader
                    ><DialogTitle>{{ t('Cancel booking') }}</DialogTitle
                    ><DialogDescription>{{
                        t(
                            'The vehicle will be released immediately. This action is recorded in audit history.',
                        )
                    }}</DialogDescription></DialogHeader
                >
                <form class="space-y-4" @submit.prevent="cancelBooking">
                    <div>
                        <Label for="cancel_reason">{{ t('Reason') }}</Label
                        ><textarea
                            id="cancel_reason"
                            v-model="cancelForm.reason"
                            class="admin-textarea mt-2"
                            rows="4"
                        /><InputError
                            class="mt-1"
                            :message="
                                cancelForm.errors.reason ||
                                domainError(cancelForm.errors, 'action')
                            "
                        />
                    </div>
                    <DialogFooter
                        ><Button
                            type="button"
                            variant="outline"
                            @click="cancelOpen = false"
                            >{{ t('Keep booking') }}</Button
                        ><Button
                            type="submit"
                            variant="destructive"
                            :disabled="cancelForm.processing"
                            ><XCircle />{{ t('Cancel booking') }}</Button
                        ></DialogFooter
                    >
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="noShowOpen">
            <DialogContent>
                <DialogHeader
                    ><DialogTitle>{{ t('Mark as no-show') }}</DialogTitle
                    ><DialogDescription>{{
                        t(
                            'The booking must be approved and its pickup time must have passed.',
                        )
                    }}</DialogDescription></DialogHeader
                >
                <form class="space-y-4" @submit.prevent="markNoShow">
                    <div>
                        <Label for="no_show_reason">{{
                            t('Reason (optional)')
                        }}</Label
                        ><textarea
                            id="no_show_reason"
                            v-model="noShowForm.reason"
                            class="admin-textarea mt-2"
                            rows="3"
                        /><InputError
                            class="mt-1"
                            :message="
                                noShowForm.errors.reason ||
                                domainError(noShowForm.errors, 'action')
                            "
                        />
                    </div>
                    <DialogFooter
                        ><Button
                            type="button"
                            variant="outline"
                            @click="noShowOpen = false"
                            >{{ t('Close') }}</Button
                        ><Button type="submit" :disabled="noShowForm.processing"
                            ><Flag />{{ t('Confirm no-show') }}</Button
                        ></DialogFooter
                    >
                </form>
            </DialogContent>
        </Dialog>
        <Dialog v-model:open="completeOpen"
            ><DialogContent viewport-scroll data-booking-complete-dialog
                ><DialogHeader
                    ><DialogTitle>{{ t('Complete rental?') }}</DialogTitle
                    ><DialogDescription>{{
                        t(
                            'Confirm that the vehicle has been returned. It will be free for new bookings immediately. This booking will stay in history; dates, payments and the saved price stay unchanged.',
                        )
                    }}</DialogDescription></DialogHeader
                >
                <p
                    v-if="completionLoading"
                    class="text-sm text-muted-foreground"
                    role="status"
                >
                    {{ t('Checking planned return…') }}
                </p>
                <div
                    v-else-if="!completionLoaded"
                    class="flex items-center justify-between gap-3 text-sm"
                >
                    <p role="alert">
                        {{ t('Could not check the planned return.') }}
                    </p>
                    <Button variant="outline" @click="refreshCompletion">
                        {{ t('Retry') }}
                    </Button>
                </div>
                <p
                    v-else-if="!booking.actions.complete"
                    class="text-sm text-muted-foreground"
                    role="status"
                >
                    {{
                        t(
                            'The booking changed and this action is no longer available. Refresh and try again.',
                        )
                    }}
                </p>
                <dl
                    v-else-if="booking.planned_return"
                    data-booking-planned-return
                    class="space-y-1 text-sm"
                >
                    <dt class="font-medium">{{ t('Planned return') }}</dt>
                    <dd class="text-muted-foreground">
                        {{
                            booking.planned_return.at
                                ? formatDateTime(
                                      booking.planned_return.at,
                                      booking.planned_return.timezone,
                                      true,
                                  )
                                : formatDate(booking.planned_return.date)
                        }}
                        · {{ booking.planned_return.timezone }}
                        <span v-if="!booking.planned_return.at" class="block">
                            {{ t('Return time not set') }}
                        </span>
                    </dd>
                </dl>
                <p
                    v-if="
                        completionLoaded &&
                        booking.actions.complete &&
                        booking.completion_is_early
                    "
                    data-booking-early-return-warning
                    class="rounded-lg border border-amber-500 p-3 text-sm"
                    role="alert"
                >
                    {{
                        t(
                            booking.planned_return?.at
                                ? 'The planned return time has not arrived. Confirm that this is an early return.'
                                : 'The planned return date has not arrived. Confirm that this is an early return.',
                        )
                    }}
                </p>
                <InputError
                    :message="domainError(actionForm.errors, 'action')"
                /><DialogFooter
                    ><Button variant="outline" @click="completeOpen = false">{{
                        t('Keep rental active')
                    }}</Button
                    ><Button
                        :disabled="
                            actionForm.processing ||
                            !completionLoaded ||
                            !booking.actions.complete
                        "
                        @click="completeRental"
                        >{{ t('Confirm completion') }}</Button
                    ></DialogFooter
                ></DialogContent
            ></Dialog
        >
        <Dialog v-model:open="restoreOpen"
            ><DialogContent viewport-scroll data-booking-restore-dialog
                ><DialogHeader
                    ><DialogTitle>{{ t('Restore active rental') }}</DialogTitle
                    ><DialogDescription>{{
                        t(
                            'The rental will become active and reserve the vehicle for its original dates again. Availability will be checked first. Dates, payments and the saved price stay unchanged. A reason is required and saved in history.',
                        )
                    }}</DialogDescription></DialogHeader
                >
                <form class="space-y-4" @submit.prevent="restoreCompletion">
                    <div>
                        <Label for="restore-completion-reason">{{
                            t('Reason')
                        }}</Label
                        ><textarea
                            id="restore-completion-reason"
                            v-model="restoreForm.reason"
                            class="admin-textarea mt-2"
                            rows="4"
                            maxlength="2000"
                            required
                        /><InputError
                            :message="
                                restoreForm.errors.reason ||
                                domainError(restoreForm.errors, 'action') ||
                                restoreForm.errors.completion_history_id
                            "
                        />
                    </div>
                    <DialogFooter
                        ><Button
                            type="button"
                            variant="outline"
                            @click="restoreOpen = false"
                            >{{ t('Close') }}</Button
                        ><Button
                            type="submit"
                            :disabled="
                                restoreForm.processing ||
                                !restoreForm.reason.trim()
                            "
                            >{{ t('Restore active rental') }}</Button
                        ></DialogFooter
                    >
                </form></DialogContent
            ></Dialog
        >
    </div>
</template>

<style scoped>
/* Panels keep their dividers whatever order the administrator chose. */
.booking-panel {
    border-bottom: 1px solid var(--border);
}
.booking-panel-move {
    display: flex;
    justify-content: flex-end;
}
</style>
