<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import { AlertTriangle, Bike, CheckCheck } from '@lucide/vue';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import BookingStatusBadge from '@/components/bookings/BookingStatusBadge.vue';
import { Button } from '@/components/ui/button';
import { useLocale } from '@/composables/useLocale';
import { formatDate, formatMoney, shortBookingId } from '@/lib/bookings';
import { rentalDaysBetween } from '@/lib/rentalAverage';
import BookingDailySplit from '@/components/bookings/BookingDailySplit.vue';

import type { BookingGroupSummary } from '@/types';

const props = defineProps<{
    group: BookingGroupSummary;
    canApprove: boolean;
    approveUrl: string;
}>();
const { t } = useLocale();

const form = useForm({});
const activeCount = computed(
    () => props.group.bookings.filter((member) => !member.removed).length,
);
const error = computed(() => {
    const message = (form.errors as Record<string, string | undefined>).action;

    return message ? t(message) : undefined;
});

function approveAll(): void {
    form.post(props.approveUrl, { preserveScroll: true });
}
</script>

<template>
    <section
        class="border-b bg-muted/20 px-4 py-5 sm:px-6 lg:px-8"
        aria-labelledby="booking-group-heading"
        data-booking-group
    >
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-2">
                <Bike class="size-5 text-muted-foreground" />
                <h2 id="booking-group-heading" class="font-semibold">
                    {{ t('Bikes in this booking') }}: {{ activeCount }}
                </h2>
            </div>
            <Button
                v-if="canApprove"
                :disabled="form.processing"
                data-approve-group
                @click="approveAll"
            >
                <CheckCheck />{{ t('Approve all bikes') }}
            </Button>
        </div>
        <p
            v-if="!group.same_period"
            role="alert"
            class="mt-3 flex items-center gap-2 text-sm text-amber-700 dark:text-amber-400"
            data-group-dates-differ
        >
            <AlertTriangle class="size-4 shrink-0" />{{
                t(
                    'The bikes have different dates. Align them before sending one link to the customer.',
                )
            }}
        </p>
        <ul class="mt-4 divide-y rounded-md border bg-background">
            <li
                v-for="member in group.bookings"
                :key="member.public_id"
                class="flex flex-wrap items-center gap-x-4 gap-y-1 px-3 py-2 text-sm"
                :class="member.removed ? 'opacity-60' : ''"
                data-group-member
            >
                <span class="min-w-0 flex-1 truncate font-medium">
                    {{ member.vehicle_name }}
                </span>
                <span class="text-muted-foreground">
                    {{ formatDate(member.starts_on) }} —
                    {{ formatDate(member.ends_on) }}
                </span>
                <BookingStatusBadge :status="member.status" />
                <span class="w-28 text-right tabular-nums">
                    <template
                        v-if="member.final_total !== null && member.currency"
                        >{{ formatMoney(member.final_total, member.currency)
                        }}<BookingDailySplit
                            :total="member.final_total"
                            :days="
                                rentalDaysBetween(
                                    member.starts_on,
                                    member.ends_on,
                                )
                            "
                            :currency="member.currency"
                    /></template>
                </span>
                <span
                    v-if="member.current"
                    class="w-24 text-right font-mono text-xs text-muted-foreground"
                    >{{ t('This booking') }}</span
                >
                <Link
                    v-else
                    :href="`/bookings/${member.public_id}`"
                    class="w-24 text-right font-mono text-xs underline underline-offset-2"
                    data-group-member-link
                    >#{{ shortBookingId(member.public_id) }}</Link
                >
            </li>
        </ul>
        <p
            v-if="group.total"
            class="mt-3 flex justify-end gap-2 text-sm"
            data-group-total
        >
            <span class="text-muted-foreground">{{
                t('Total for all bikes')
            }}</span>
            <strong class="tabular-nums">{{
                formatMoney(group.total.final_total, group.total.currency)
            }}</strong>
        </p>
        <InputError :message="error" />
    </section>
</template>
