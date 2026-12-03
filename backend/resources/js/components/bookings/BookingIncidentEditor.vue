<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useLocale } from '@/composables/useLocale';
import type { BookingDetail } from '@/types';

const props = defineProps<{
    booking: BookingDetail;
    returnTo: string | null;
}>();
const { t } = useLocale();
function defaults() {
    return {
        expected_details_version: props.booking.details_version,
        incident_amount_thb: props.booking.incident_amount_thb ?? '',
        incident_reason: props.booking.incident_reason ?? '',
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
function submit(): void {
    saved.value = false;
    const query = props.returnTo
        ? `?${new URLSearchParams({ return_to: props.returnTo })}`
        : '';
    form.transform((data) => ({
        ...data,
        incident_amount_thb: data.incident_amount_thb.trim() || null,
        incident_reason: data.incident_reason.trim() || null,
    })).patch(`/bookings/${props.booking.public_id}/details${query}`, {
        preserveScroll: true,
        onSuccess: () => {
            form.defaults(defaults());
            form.reset();
            saved.value = true;
        },
    });
}
</script>

<template>
    <form
        class="space-y-2 rounded-lg border p-4"
        data-booking-incident
        @submit.prevent="submit"
    >
        <div class="grid gap-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
            <div class="space-y-2">
                <Label for="booking-incident-amount">{{
                    t('Incident amount, THB (optional)')
                }}</Label>
                <Input
                    id="booking-incident-amount"
                    v-model="form.incident_amount_thb"
                    inputmode="decimal"
                    :disabled="form.processing"
                />
            </div>
            <div class="space-y-2">
                <Label for="booking-incident-reason">{{
                    t('Reason (optional)')
                }}</Label>
                <textarea
                    id="booking-incident-reason"
                    v-model="form.incident_reason"
                    class="admin-textarea transition-[color,background-color,border-color,box-shadow] duration-350 ease-[cubic-bezier(0.22,1,0.36,1)] motion-reduce:transition-none"
                    maxlength="2000"
                    rows="2"
                    aria-describedby="booking-incident-privacy"
                    :disabled="form.processing"
                ></textarea>
                <p
                    id="booking-incident-privacy"
                    class="text-xs text-muted-foreground"
                >
                    {{
                        t(
                            'Visible only to administrators with full access. Up to 2000 characters.',
                        )
                    }}
                </p>
            </div>
        </div>
        <p class="text-xs text-muted-foreground">
            {{ t('Saved separately. The rental total does not change.') }}
        </p>
        <div
            v-if="form.hasErrors"
            role="alert"
            class="text-sm text-destructive"
        >
            <p v-for="(message, field) in form.errors" :key="field">
                {{ t(message ?? '') }}
            </p>
        </div>
        <div class="flex items-center gap-3">
            <Button
                type="submit"
                size="sm"
                variant="outline"
                :disabled="form.processing || !form.isDirty"
                >{{ t('Save incident details') }}</Button
            >
            <span v-if="saved" role="status" class="text-sm text-emerald-600">{{
                t('Saved')
            }}</span>
        </div>
    </form>
</template>
