<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import {
    ArrowLeft,
    CalendarRange,
    ExternalLink,
    MessageSquareText,
    Pencil,
    Phone,
    Send,
    Wallet,
} from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import BookingDailySplit from '@/components/bookings/BookingDailySplit.vue';
import BookingManagement from '@/components/bookings/BookingManagement.vue';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { getActiveLocale, useLocale } from '@/composables/useLocale';
import {
    bookingStatusClasses,
    bookingStatusLabels,
    formatMoney,
} from '@/lib/bookings';
import type {
    BookingDetail,
    BookingStatus,
    BookingWindowAction,
    TimelineStatusColors,
} from '@/types';

// A booking opened from a timeline bar, over the timeline: the main facts, and
// for managers the full booking editor of the booking page ("edit" mode). The
// server sends the same projections as the booking page, so operators never
// receive prices, payments or actions. Changes made here come back to the
// timeline (X-Timeline-Stay) instead of opening the booking page.
type Payment = {
    amount: string | null;
    currency: string | null;
    received: boolean;
};
type PeekBooking = {
    public_id: string;
    status: BookingStatus;
    customer: { name: string; phone: string | null; telegram: string | null };
    vehicle: { name: string };
    starts_on: string;
    ends_on: string;
    pickup_time: string | null;
    return_time: string | null;
    total_days: number;
    client_comment: string | null;
    admin_note: string | null;
    price?: { final_total: number; currency: string } | null;
    payments?: { prepayment: Payment; deposit: Payment };
};

const props = defineProps<{
    open: boolean;
    publicId: string | null;
    href: string | null;
    /** The timeline address that saved changes return to. */
    returnTo: string;
    mode: 'view' | 'edit';
    /** Edit mode: the action picked in the timeline menu, opened right away. */
    initialAction?: BookingWindowAction | null;
    /** Changes with every menu pick, so the same action can open again. */
    actionKey?: number;
}>();
const emit = defineEmits<{
    'update:open': [open: boolean];
    'update:mode': [mode: 'view' | 'edit'];
}>();

const { t } = useLocale();
const booking = ref<PeekBooking | null>(null);
const detail = ref<BookingDetail | null>(null);
const canManage = ref(false);
const statusColors = ref<TimelineStatusColors | undefined>(undefined);
const loading = ref(false);
const failed = ref(false);
let request = 0;

const editing = computed(
    () => props.mode === 'edit' && canManage.value && detail.value !== null,
);

async function load(publicId: string, keep: boolean): Promise<void> {
    const current = ++request;

    if (!keep) {
        booking.value = null;
        detail.value = null;
    }

    failed.value = false;
    loading.value = !keep;

    try {
        const response = await fetch(
            `/timeline/bookings/${encodeURIComponent(publicId)}`,
            {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
            },
        );

        if (!response.ok) {
            throw new Error(String(response.status));
        }

        const data = (await response.json()) as {
            booking: PeekBooking;
            detail: BookingDetail;
            can_manage: boolean;
            status_colors: TimelineStatusColors;
        };

        if (current === request) {
            booking.value = data.booking;
            detail.value = data.can_manage ? data.detail : null;
            canManage.value = data.can_manage;
            statusColors.value = data.status_colors;
        }
    } catch {
        if (current === request) {
            failed.value = true;
        }
    } finally {
        if (current === request) {
            loading.value = false;
        }
    }
}

watch(
    () => [props.open, props.publicId] as const,
    ([open, publicId]) => {
        if (open && publicId) {
            void load(publicId, false);
        }
    },
    { immediate: true },
);

// While the editor is open, every change it sends asks the server to come back
// to the timeline; after any finished visit the window shows fresh data.
const stopListening: Array<() => void> = [];
onMounted(() => {
    stopListening.push(
        router.on('before', (event) => {
            const visit = event.detail.visit;

            if (props.open && props.mode === 'edit' && visit.method !== 'get') {
                visit.headers = { ...visit.headers, 'X-Timeline-Stay': '1' };
            }
        }),
        router.on('success', () => {
            if (props.open && props.publicId && booking.value) {
                void load(props.publicId, true);
            }
        }),
    );
});
onBeforeUnmount(() => stopListening.forEach((stop) => stop()));

const dateFormat = computed(
    () =>
        new Intl.DateTimeFormat(
            getActiveLocale() === 'ru' ? 'ru-RU' : 'en-GB',
            {
                weekday: 'short',
                day: 'numeric',
                month: 'short',
                year: 'numeric',
                timeZone: 'UTC',
            },
        ),
);

function formatDay(value: string, time: string | null): string {
    const date = new Date(`${value}T00:00:00Z`);
    const day = Number.isNaN(date.getTime())
        ? value
        : dateFormat.value.format(date);

    return time ? `${day}, ${time}` : day;
}

function telegramHref(value: string): string {
    return `https://t.me/${value.replace(/^@/, '')}`;
}

function paymentText(payment: Payment): string {
    if (payment.amount === null || Number(payment.amount) === 0) {
        return '—';
    }

    return `${formatMoney(payment.amount, payment.currency ?? 'THB')} · ${t(
        payment.received ? 'Received' : 'Not received',
    )}`;
}
</script>

<template>
    <Sheet :open="open" @update:open="emit('update:open', $event)">
        <SheetContent
            side="right"
            class="w-full gap-0 overflow-hidden p-0"
            :class="editing ? 'sm:max-w-[min(72rem,96vw)]' : 'sm:max-w-md'"
            data-timeline-booking-peek
            :data-mode="editing ? 'edit' : 'view'"
        >
            <SheetHeader class="shrink-0 border-b px-5 py-4 pr-12">
                <SheetTitle class="truncate">
                    {{ booking?.customer.name ?? t('Booking details') }}
                </SheetTitle>
                <SheetDescription class="flex flex-wrap items-center gap-2">
                    <span v-if="booking" class="truncate">{{
                        booking.vehicle.name
                    }}</span>
                    <span
                        v-if="booking"
                        class="inline-flex rounded-md border px-2 py-0.5 text-xs font-semibold"
                        :class="bookingStatusClasses[booking.status]"
                        >{{ t(bookingStatusLabels[booking.status]) }}</span
                    >
                </SheetDescription>
            </SheetHeader>

            <div
                v-if="editing && detail"
                class="min-h-0 flex-1 overflow-y-auto"
                data-timeline-booking-editor
            >
                <BookingManagement
                    :key="`${detail.public_id}:${actionKey ?? 0}`"
                    embedded
                    :booking="detail"
                    :return_to="returnTo"
                    :status-colors="statusColors"
                    :initial-action="initialAction ?? null"
                />
            </div>
            <div v-else class="min-h-0 flex-1 overflow-y-auto px-5 py-4">
                <p
                    v-if="loading"
                    class="text-sm text-muted-foreground"
                    role="status"
                >
                    {{ t('Loading...') }}
                </p>
                <p
                    v-else-if="failed"
                    class="text-sm text-destructive"
                    role="alert"
                >
                    {{ t('Could not load the booking.') }}
                </p>
                <dl v-else-if="booking" class="space-y-4 text-sm">
                    <div class="flex gap-3">
                        <CalendarRange
                            class="mt-0.5 size-4 shrink-0 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <div class="min-w-0 space-y-1">
                            <div>
                                <dt class="text-xs text-muted-foreground">
                                    {{ t('Pickup date') }}
                                </dt>
                                <dd class="font-medium">
                                    {{
                                        formatDay(
                                            booking.starts_on,
                                            booking.pickup_time,
                                        )
                                    }}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-xs text-muted-foreground">
                                    {{ t('Return') }}
                                </dt>
                                <dd class="font-medium">
                                    {{
                                        formatDay(
                                            booking.ends_on,
                                            booking.return_time,
                                        )
                                    }}
                                </dd>
                            </div>
                            <dd class="text-xs text-muted-foreground">
                                {{
                                    t('Days count', {
                                        count: booking.total_days,
                                    })
                                }}
                            </dd>
                        </div>
                    </div>

                    <div
                        v-if="
                            booking.customer.phone || booking.customer.telegram
                        "
                        class="flex gap-3"
                    >
                        <Phone
                            class="mt-0.5 size-4 shrink-0 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <div class="min-w-0 space-y-1">
                            <dt class="text-xs text-muted-foreground">
                                {{ t('Contacts') }}
                            </dt>
                            <dd v-if="booking.customer.phone">
                                <a
                                    :href="`tel:${booking.customer.phone}`"
                                    class="font-medium underline-offset-4 hover:underline"
                                    >{{ booking.customer.phone }}</a
                                >
                            </dd>
                            <dd
                                v-if="booking.customer.telegram"
                                class="flex items-center gap-1.5"
                            >
                                <Send
                                    class="size-3.5 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                <a
                                    :href="
                                        telegramHref(booking.customer.telegram)
                                    "
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="font-medium underline-offset-4 hover:underline"
                                    >{{ booking.customer.telegram }}</a
                                >
                            </dd>
                        </div>
                    </div>

                    <div
                        v-if="booking.price || booking.payments"
                        class="flex gap-3"
                    >
                        <Wallet
                            class="mt-0.5 size-4 shrink-0 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <div class="min-w-0 flex-1 space-y-1">
                            <div v-if="booking.price">
                                <dt class="text-xs text-muted-foreground">
                                    {{ t('Total') }}
                                </dt>
                                <dd class="text-base font-semibold">
                                    {{
                                        formatMoney(
                                            booking.price.final_total,
                                            booking.price.currency,
                                        )
                                    }}
                                    <BookingDailySplit
                                        :total="booking.price.final_total"
                                        :days="booking.total_days"
                                        :currency="booking.price.currency"
                                    />
                                </dd>
                            </div>
                            <template v-if="booking.payments">
                                <div class="flex justify-between gap-3">
                                    <dt class="text-muted-foreground">
                                        {{ t('Prepayment') }}
                                    </dt>
                                    <dd class="text-right">
                                        {{
                                            paymentText(
                                                booking.payments.prepayment,
                                            )
                                        }}
                                    </dd>
                                </div>
                                <div class="flex justify-between gap-3">
                                    <dt class="text-muted-foreground">
                                        {{ t('Security deposit') }}
                                    </dt>
                                    <dd class="text-right">
                                        {{
                                            paymentText(
                                                booking.payments.deposit,
                                            )
                                        }}
                                    </dd>
                                </div>
                            </template>
                        </div>
                    </div>

                    <div
                        v-if="booking.client_comment || booking.admin_note"
                        class="flex gap-3"
                    >
                        <MessageSquareText
                            class="mt-0.5 size-4 shrink-0 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <div class="min-w-0 space-y-2">
                            <div v-if="booking.client_comment">
                                <dt class="text-xs text-muted-foreground">
                                    {{ t('Client comment') }}
                                </dt>
                                <dd class="break-words whitespace-pre-line">
                                    {{ booking.client_comment }}
                                </dd>
                            </div>
                            <div v-if="booking.admin_note">
                                <dt class="text-xs text-muted-foreground">
                                    {{ t('Admin note') }}
                                </dt>
                                <dd class="break-words whitespace-pre-line">
                                    {{ booking.admin_note }}
                                </dd>
                            </div>
                        </div>
                    </div>
                </dl>
            </div>

            <div class="flex shrink-0 flex-wrap gap-2 border-t px-5 py-3">
                <Button
                    v-if="editing"
                    type="button"
                    variant="outline"
                    @click="emit('update:mode', 'view')"
                >
                    <ArrowLeft />{{ t('Summary') }}
                </Button>
                <Button
                    v-else-if="canManage && detail"
                    type="button"
                    class="flex-1"
                    data-timeline-booking-edit
                    @click="emit('update:mode', 'edit')"
                >
                    <Pencil />{{ t('Edit booking') }}
                </Button>
                <Button
                    v-if="href"
                    as-child
                    :variant="canManage ? 'outline' : 'default'"
                    :class="canManage ? '' : 'flex-1'"
                >
                    <Link :href="href"
                        ><ExternalLink />{{ t('Open booking') }}</Link
                    >
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    @click="emit('update:open', false)"
                >
                    {{ t('Close') }}
                </Button>
            </div>
        </SheetContent>
    </Sheet>
</template>
