<script setup lang="ts">
import { useLocale } from '@/composables/useLocale';
import { formatDateTime } from '@/lib/bookings';
import type { BookingDetail } from '@/types';

/*
 * Every recorded change of a booking besides status changes: who, when and
 * what (before → after for dates, times, delivery fees and the return).
 */
defineProps<{ entries: BookingDetail['change_log'] }>();
const { t } = useLocale();

const actions: Record<string, string> = {
    'booking.details_updated': 'Details changed',
    'booking.dates_changed': 'Dates changed',
    'booking.vehicle_changed': 'Vehicle changed',
    'booking.vehicle_swapped': 'Vehicle swapped',
    'booking.extended': 'Rental extended',
    'booking.options_changed': 'Options changed by the client',
    'booking.admin_note_changed': 'Internal note changed',
    'booking.return_time_corrected': 'Return time corrected',
    'booking.rental_policy_overridden': 'Rental rules overridden',
    'booking.reoffered': 'Another vehicle offered',
    'booking.group_vehicle_added': 'Vehicle added to the group',
};
const fields: Record<string, string> = {
    starts_on: 'Start date',
    ends_on: 'End date',
    pickup_time: 'Pickup time',
    return_time: 'Return time',
    completed_at: 'Actually returned',
    contact_name: 'Name',
    payments: 'Payments',
    prepayment_amount: 'Prepayment',
    prepayment_currency: 'Prepayment',
    prepayment_received_at: 'Prepayment',
    deposit_amount: 'Deposit',
    deposit_currency: 'Deposit',
    deposit_received_at: 'Deposit',
    passport_held_as_deposit: 'Passport as deposit',
    incident_amount_thb: 'Damage or fine',
    incident_reason: 'Damage or fine',
    delivery_start_fee_thb: 'Delivery to customer',
    delivery_finish_fee_thb: 'Pickup from customer',
    delivery_required: 'Delivery',
    delivery_address: 'Delivery',
    helmets_quantity: 'Helmets',
    admin_note: 'Internal note',
    final_total: 'Total',
};
const actors: Record<string, string> = {
    admin: 'Administrator',
    customer: 'Client',
    service: 'Connected service',
    system: 'System',
};

function value(raw: unknown): string {
    if (raw === null || raw === undefined || raw === '') {
        return '—';
    }

    if (typeof raw === 'string' && /^\d{4}-\d{2}-\d{2}T/.test(raw)) {
        return formatDateTime(raw);
    }

    return String(raw);
}

function changes(entry: BookingDetail['change_log'][number]) {
    const shown = new Set([
        ...Object.keys(entry.old),
        ...Object.keys(entry.new),
    ]);
    const detailed = [...shown]
        .filter((key) => entry.old[key] !== entry.new[key])
        .map((key) => ({
            key,
            label: t(fields[key] ?? key),
            text: `${value(entry.old[key])} → ${value(entry.new[key])}`,
        }));
    const plain = [
        ...new Set(
            entry.fields
                .filter((key) => !shown.has(key))
                .map((key) => t(fields[key] ?? key)),
        ),
    ];

    return { detailed, plain };
}
</script>

<template>
    <div v-if="entries.length" class="mt-6" data-booking-change-log>
        <h3 class="mb-3 text-sm font-semibold">{{ t('Change log') }}</h3>
        <ol class="space-y-3">
            <li
                v-for="entry in entries"
                :key="entry.id"
                class="border-b pb-3 text-sm last:border-b-0"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p class="font-medium">
                        {{ t(actions[entry.action] ?? entry.action) }}
                    </p>
                    <time class="text-xs text-muted-foreground">{{
                        formatDateTime(entry.created_at)
                    }}</time>
                </div>
                <p class="mt-0.5 text-muted-foreground">
                    {{
                        entry.actor_name ||
                        t(actors[entry.actor_type] ?? entry.actor_type)
                    }}
                    <span v-if="entry.actor_name">
                        ·
                        {{
                            t(actors[entry.actor_type] ?? entry.actor_type)
                        }}</span
                    >
                </p>
                <ul
                    v-if="changes(entry).detailed.length"
                    class="mt-1 space-y-0.5 tabular-nums"
                >
                    <li v-for="row in changes(entry).detailed" :key="row.key">
                        <span class="text-muted-foreground"
                            >{{ row.label }}:</span
                        >
                        {{ row.text }}
                    </li>
                </ul>
                <p
                    v-if="changes(entry).plain.length"
                    class="mt-1 text-muted-foreground"
                >
                    {{ changes(entry).plain.join(', ') }}
                </p>
            </li>
        </ol>
    </div>
</template>
