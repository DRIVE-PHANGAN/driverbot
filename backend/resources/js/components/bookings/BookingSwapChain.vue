<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowRightLeft } from '@lucide/vue';
import BookingStatusBadge from '@/components/bookings/BookingStatusBadge.vue';
import { useLocale } from '@/composables/useLocale';
import { formatDate, formatMoney, shortBookingId } from '@/lib/bookings';
import type { BookingSwapChain } from '@/types';

defineProps<{ chain: BookingSwapChain }>();
const { t } = useLocale();
</script>

<template>
    <section
        class="border-b bg-muted/20 px-4 py-5 sm:px-6 lg:px-8"
        aria-labelledby="booking-swap-heading"
        data-booking-swap-chain
    >
        <div class="flex flex-wrap items-center gap-2">
            <ArrowRightLeft class="size-5 text-muted-foreground" />
            <h2 id="booking-swap-heading" class="font-semibold">
                {{ t('Rental with a bike swap') }}
            </h2>
            <span
                v-if="chain.starts_on && chain.ends_on"
                class="text-sm text-muted-foreground"
            >
                {{ formatDate(chain.starts_on) }} —
                {{ formatDate(chain.ends_on) }}
            </span>
        </div>
        <ol class="mt-4 divide-y rounded-md border bg-background">
            <li
                v-for="(piece, index) in chain.bookings"
                :key="piece.public_id"
                class="flex flex-wrap items-center gap-x-4 gap-y-1 px-3 py-2 text-sm"
                :class="piece.removed ? 'opacity-60' : ''"
                data-swap-piece
            >
                <span class="w-5 text-muted-foreground tabular-nums"
                    >{{ index + 1 }}.</span
                >
                <span class="min-w-0 flex-1 truncate font-medium">
                    {{ piece.vehicle_name }}
                </span>
                <span class="text-muted-foreground">
                    {{ formatDate(piece.starts_on) }}
                    <template v-if="piece.pickup_time">{{
                        piece.pickup_time
                    }}</template>
                    — {{ formatDate(piece.ends_on) }}
                    <template v-if="piece.return_time">{{
                        piece.return_time
                    }}</template>
                </span>
                <BookingStatusBadge :status="piece.status" />
                <span class="w-28 text-right tabular-nums">
                    <template
                        v-if="piece.final_total !== null && piece.currency"
                        >{{
                            formatMoney(piece.final_total, piece.currency)
                        }}</template
                    >
                </span>
                <span
                    v-if="piece.current"
                    class="w-24 text-right font-mono text-xs text-muted-foreground"
                    >{{ t('This booking') }}</span
                >
                <Link
                    v-else
                    :href="`/bookings/${piece.public_id}`"
                    class="w-24 text-right font-mono text-xs underline underline-offset-2"
                    data-swap-piece-link
                    >#{{ shortBookingId(piece.public_id) }}</Link
                >
            </li>
        </ol>
        <p
            v-if="chain.total"
            class="mt-3 flex justify-end gap-2 text-sm"
            data-swap-total
        >
            <span class="text-muted-foreground">{{
                t('Total for the whole rental')
            }}</span>
            <strong class="tabular-nums">{{
                formatMoney(chain.total.final_total, chain.total.currency)
            }}</strong>
        </p>
    </section>
</template>
