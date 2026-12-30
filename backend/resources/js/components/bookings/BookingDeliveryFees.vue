<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useLocale } from '@/composables/useLocale';
import type { BookingDetail } from '@/types';

/*
 * Delivery fees of one booking: bringing the bike (start) and collecting it
 * (finish). Editable at any status, also after completion, because Finance
 * counts them as booking income.
 */
const props = defineProps<{
    booking: BookingDetail;
    returnTo: string | null;
}>();
const { t } = useLocale();

function amount(value: number | null): string {
    return value === null ? '' : String(value);
}
function defaults() {
    return {
        expected_details_version: props.booking.details_version,
        delivery_start_fee_thb: amount(
            props.booking.options.delivery_start_fee_thb,
        ),
        delivery_finish_fee_thb: amount(
            props.booking.options.delivery_finish_fee_thb,
        ),
    };
}
const form = useForm(defaults());
const saved = ref(false);
watch(
    () => props.booking.details_version,
    () => {
        if (!form.isDirty) {
            form.defaults(defaults());
            form.reset();
        }
    },
);
// A number input's v-model hands back a number once typed in, so accept both.
function toFee(value: string | number | null | undefined): number | null {
    const text = String(value ?? '').trim();

    return text === '' ? null : Number(text);
}
function submit(): void {
    saved.value = false;
    const query = props.returnTo
        ? `?${new URLSearchParams({ return_to: props.returnTo })}`
        : '';
    form.transform((data) => ({
        expected_details_version: data.expected_details_version,
        delivery_start_fee_thb: toFee(data.delivery_start_fee_thb),
        delivery_finish_fee_thb: toFee(data.delivery_finish_fee_thb),
    })).patch(`/bookings/${props.booking.public_id}/details${query}`, {
        preserveScroll: true,
        onSuccess: () => {
            form.defaults(defaults());
            form.reset();
            saved.value = true;
        },
    });
}
const fields = [
    { key: 'delivery_start_fee_thb', label: 'Delivery to customer' },
    { key: 'delivery_finish_fee_thb', label: 'Pickup from customer' },
] as const;
</script>

<template>
    <form
        class="mt-2 space-y-2"
        data-booking-delivery-fees
        @submit.prevent="submit"
    >
        <label
            v-for="field in fields"
            :key="field.key"
            class="flex items-center gap-2 text-sm"
        >
            <span class="min-w-0 flex-1 text-muted-foreground">
                {{ t(field.label) }}
            </span>
            <Input
                v-model="form[field.key]"
                class="h-9 w-32 shrink-0 text-right text-base tabular-nums"
                type="number"
                inputmode="numeric"
                min="0"
                max="1000000"
                step="1"
                placeholder="0"
                :aria-label="t(field.label)"
                :disabled="form.processing"
            />
            <span class="shrink-0 text-xs text-muted-foreground">THB</span>
        </label>
        <p
            v-if="form.errors.delivery_start_fee_thb"
            class="text-sm text-destructive"
        >
            {{ form.errors.delivery_start_fee_thb }}
        </p>
        <p
            v-if="form.errors.delivery_finish_fee_thb"
            class="text-sm text-destructive"
        >
            {{ form.errors.delivery_finish_fee_thb }}
        </p>
        <p
            v-if="form.errors.expected_details_version"
            class="text-sm text-destructive"
        >
            {{ form.errors.expected_details_version }}
        </p>
        <div class="flex items-center gap-3">
            <Button
                type="submit"
                size="sm"
                :disabled="form.processing || !form.isDirty"
            >
                {{ t('Save') }}
            </Button>
            <span
                v-if="saved && !form.isDirty"
                class="text-xs text-muted-foreground"
                role="status"
            >
                {{ t('Delivery fees saved.') }}
            </span>
        </div>
        <p class="text-xs text-muted-foreground">
            {{
                t(
                    'Delivery fees count as booking income in Finance and can be changed after the rental too.',
                )
            }}
        </p>
    </form>
</template>
