<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import BookingExtension from '@/components/bookings/BookingExtension.vue';
import BookingExtensionHistory from '@/components/bookings/BookingExtensionHistory.vue';
import BookingStatusBadge from '@/components/bookings/BookingStatusBadge.vue';
import BookingDailyAverage from '@/components/bookings/BookingDailyAverage.vue';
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
    formatMoney,
    shortBookingId,
} from '@/lib/bookings';
import type { BookingReviewDetail } from '@/types';

const props = defineProps<{ booking: BookingReviewDetail }>();
const { t } = useLocale();
const approveForm = useForm({});
const rejectForm = useForm({ reason: '' });
const rejectOpen = ref(false);

function approve(): void {
    if (props.booking.actions.approve) {
        approveForm.post(`/bookings/${props.booking.public_id}/approve`, {
            preserveScroll: true,
        });
    }
}
function reject(): void {
    if (!props.booking.actions.reject) {
        return;
    }

    rejectForm.reason = rejectForm.reason.trim();
    rejectForm.post(`/bookings/${props.booking.public_id}/reject`, {
        preserveScroll: true,
        onSuccess: () => {
            rejectOpen.value = false;
            rejectForm.reset();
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
                <BookingExtension :booking="booking" />
                <Button
                    v-if="booking.actions.approve"
                    :disabled="approveForm.processing"
                    @click="approve"
                    >{{ t('Approve') }}</Button
                >
                <Button
                    v-if="booking.actions.reject"
                    variant="destructive"
                    @click="rejectOpen = true"
                    >{{ t('Reject booking') }}</Button
                >
            </div>
        </header>
        <BookingExtensionHistory :items="booking.extensions ?? []" />

        <InputError
            :message="(approveForm.errors as Record<string, string>).action"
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
                            {{ t('Final price') }}
                        </dt>
                        <dd>
                            {{
                                booking.price
                                    ? formatMoney(
                                          booking.price.final_total,
                                          booking.price.currency,
                                      )
                                    : t('Not set')
                            }}
                        </dd>
                    </div>
                    <div v-if="booking.price" class="sm:col-span-2">
                        <BookingDailyAverage
                            :total="booking.price.final_total"
                            :days="
                                booking.price.total_days ?? booking.total_days
                            "
                            :currency="booking.price.currency"
                        />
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
                <p
                    v-if="booking.cancellation_reason"
                    class="break-words whitespace-pre-wrap"
                >
                    {{ booking.cancellation_reason }}
                </p>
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
                        <p
                            v-if="item.reason"
                            class="mt-1 break-words whitespace-pre-wrap"
                        >
                            {{ item.reason }}
                        </p>
                    </li>
                </ol>
            </section>
        </div>
        <Dialog v-model:open="rejectOpen">
            <DialogContent viewport-scroll>
                <DialogHeader
                    ><DialogTitle>{{ t('Reject booking') }}</DialogTitle
                    ><DialogDescription>{{
                        t(
                            'The pending request will be rejected. A reason is required.',
                        )
                    }}</DialogDescription></DialogHeader
                >
                <form class="space-y-4" @submit.prevent="reject">
                    <div>
                        <label
                            for="reject_reason"
                            class="text-sm font-medium"
                            >{{ t('Reason') }}</label
                        ><textarea
                            id="reject_reason"
                            v-model="rejectForm.reason"
                            class="admin-textarea mt-2"
                            rows="4"
                            maxlength="1000"
                            required
                        /><InputError
                            :message="
                                rejectForm.errors.reason ||
                                (rejectForm.errors as Record<string, string>)
                                    .action
                            "
                        />
                    </div>
                    <DialogFooter
                        ><Button
                            type="button"
                            variant="outline"
                            @click="rejectOpen = false"
                            >{{ t('Keep booking') }}</Button
                        ><Button
                            type="submit"
                            variant="destructive"
                            :disabled="
                                rejectForm.processing ||
                                !rejectForm.reason.trim()
                            "
                            >{{ t('Reject booking') }}</Button
                        ></DialogFooter
                    >
                </form>
            </DialogContent>
        </Dialog>
    </main>
</template>
