<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import BookingStatusBadge from '@/components/bookings/BookingStatusBadge.vue';
import BookingContacts from '@/components/bookings/BookingContacts.vue';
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
import { useLocale } from '@/composables/useLocale';
import {
    bookingStatusLabels,
    formatDate,
    formatDateTime,
    shortBookingId,
} from '@/lib/bookings';
import type { BookingReviewDetail } from '@/types';

const props = defineProps<{ booking: BookingReviewDetail }>();
const { t } = useLocale();
const completeForm = useForm({});
const completeOpen = ref(false);
const completionLoading = ref(false);
const completionLoaded = ref(false);
function refreshCompletion(): void {
    if (completionLoading.value) {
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
    completeForm.clearErrors();
    completeOpen.value = true;
    refreshCompletion();
}
function completeRental(): void {
    if (!completionLoaded.value || !props.booking.actions.complete) {
        return;
    }

    completeForm.post(`/bookings/${props.booking.public_id}/complete`, {
        preserveScroll: true,
        onSuccess: () => {
            completeOpen.value = false;
        },
    });
}
</script>

<template>
    <Head :title="`Booking ${shortBookingId(booking.public_id)}`" />
    <main class="min-w-0 flex-1 px-4 py-6 sm:px-6 lg:px-8">
        <Button as-child variant="outline"
            ><Link href="/bookings">{{ t('Back to bookings') }}</Link></Button
        >
        <header class="my-6 flex flex-wrap items-center justify-between gap-4">
            <div class="flex items-center gap-3">
                <h1 class="font-mono text-xl font-semibold">
                    #{{ shortBookingId(booking.public_id) }}
                </h1>
                <BookingStatusBadge :status="booking.status" />
            </div>
            <div class="flex flex-wrap gap-2">
                <Button
                    v-if="booking.actions.complete"
                    :disabled="completeForm.processing"
                    @click="openCompletion"
                    >{{ t('Complete') }}</Button
                >
            </div>
        </header>

        <InputError
            :message="(completeForm.errors as Record<string, string>).action"
        />
        <div class="grid gap-6 lg:grid-cols-2">
            <section class="space-y-4 rounded-xl border p-5">
                <h2 class="font-semibold">{{ t('Rental details') }}</h2>
                <dl class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <dt class="text-sm text-muted-foreground">
                            {{ t('Vehicle') }}
                        </dt>
                        <dd>
                            {{ booking.vehicle.name }}
                            {{ booking.vehicle.inventory_code }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-sm text-muted-foreground">
                            {{ t('Rental period') }}
                        </dt>
                        <dd>
                            {{ formatDate(booking.starts_on) }} –
                            {{ formatDate(booking.ends_on) }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-sm text-muted-foreground">
                            {{ t('Time') }}
                        </dt>
                        <dd>
                            {{ booking.pickup_time || t('Not set') }} –
                            {{ booking.return_time || t('Not set') }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-sm text-muted-foreground">
                            {{ t('Helmets') }}
                        </dt>
                        <dd>{{ booking.options.helmets_quantity }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-muted-foreground">
                            {{ t('Delivery') }}
                        </dt>
                        <dd>
                            {{
                                booking.options.delivery_required
                                    ? t('Required')
                                    : t('Pickup')
                            }}
                            <p
                                v-if="booking.options.delivery_address"
                                class="break-words"
                            >
                                {{ booking.options.delivery_address }}
                            </p>
                        </dd>
                    </div>
                </dl>
                <p
                    v-if="booking.client_comment"
                    class="break-words whitespace-pre-wrap"
                >
                    {{ booking.client_comment }}
                </p>
                <div v-if="booking.admin_note">
                    <h3 class="text-sm font-medium">
                        {{ t('Internal note') }}
                    </h3>
                    <p class="mt-1 break-words whitespace-pre-wrap">
                        {{ booking.admin_note }}
                    </p>
                </div>
            </section>
            <section class="space-y-4 rounded-xl border p-5">
                <h2 class="font-semibold">{{ t('Customer') }}</h2>
                <p class="font-medium">{{ booking.customer.name }}</p>
                <BookingContacts :customer="booking.customer" />
            </section>
            <section class="space-y-4 rounded-xl border p-5 lg:col-span-2">
                <h2 class="font-semibold">{{ t('Status history') }}</h2>
                <ol class="divide-y">
                    <li
                        v-for="(item, index) in booking.status_history"
                        :key="index"
                        class="py-3"
                    >
                        <p>
                            {{
                                item.from_status
                                    ? t(bookingStatusLabels[item.from_status]) +
                                      ' → '
                                    : ''
                            }}{{ t(bookingStatusLabels[item.to_status]) }}
                        </p>
                        <time class="text-sm text-muted-foreground">{{
                            formatDateTime(item.created_at)
                        }}</time>
                    </li>
                </ol>
            </section>
        </div>
        <Dialog v-model:open="completeOpen">
            <DialogContent viewport-scroll data-booking-complete-dialog>
                <DialogHeader>
                    <DialogTitle>{{ t('Complete rental?') }}</DialogTitle>
                    <DialogDescription>{{
                        t(
                            'Confirm that the vehicle has been returned. It will be free for new bookings immediately. This booking will stay in history; dates, payments and the saved price stay unchanged.',
                        )
                    }}</DialogDescription>
                </DialogHeader>
                <p v-if="completionLoading" role="status">
                    {{ t('Checking planned return…') }}
                </p>
                <div v-else-if="!completionLoaded" class="space-y-2">
                    <p role="alert">
                        {{ t('Could not check the planned return.') }}
                    </p>
                    <Button variant="outline" @click="refreshCompletion">{{
                        t('Retry')
                    }}</Button>
                </div>
                <p v-else-if="!booking.actions.complete" role="status">
                    {{
                        t(
                            'The booking changed and this action is no longer available. Refresh and try again.',
                        )
                    }}
                </p>
                <dl
                    v-else-if="booking.planned_return"
                    data-booking-planned-return
                    class="text-sm"
                >
                    <dt class="font-medium">{{ t('Planned return') }}</dt>
                    <dd>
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
                    </dd>
                </dl>
                <p
                    v-if="
                        completionLoaded &&
                        booking.actions.complete &&
                        booking.completion_is_early
                    "
                    role="alert"
                    data-booking-early-return-warning
                    class="rounded-lg border border-amber-500 p-3 text-sm"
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
                    :message="
                        (completeForm.errors as Record<string, string>).action
                    "
                />
                <DialogFooter>
                    <Button variant="outline" @click="completeOpen = false">{{
                        t('Keep rental active')
                    }}</Button>
                    <Button
                        :disabled="
                            completeForm.processing ||
                            !completionLoaded ||
                            !booking.actions.complete
                        "
                        @click="completeRental"
                        >{{ t('Confirm completion') }}</Button
                    >
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </main>
</template>
