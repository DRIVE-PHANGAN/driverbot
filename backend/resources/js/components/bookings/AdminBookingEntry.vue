<script setup lang="ts">
import { computed, watch } from 'vue';
import AdminSelect from '@/components/AdminSelect.vue';
import InputError from '@/components/InputError.vue';
import { useLocale } from '@/composables/useLocale';
import { rentalStartHasPassed } from '@/lib/rentalPeriod';
import { timelineColorStyle } from '@/lib/timeline';
import type { TimelineOccupancyStatus, TimelineStatusColors } from '@/types';
const mode = defineModel<'standard' | 'historical'>('mode', { required: true });
const status = defineModel<string>('status', { required: true });
const reason = defineModel<string>('reason', { required: true });
const confirmed = defineModel<boolean>('confirmed', { required: true });
const props = withDefaults(
    defineProps<{
        id: string;
        errors?: Record<string, string | undefined>;
        statusColors?: TimelineStatusColors;
        startsOn?: string;
        pickupTime?: string;
    }>(),
    { errors: () => ({}), startsOn: '', pickupTime: '' },
);
const { t } = useLocale();
watch(mode, (value) => {
    status.value = value === 'historical' ? 'active' : 'approved';
    confirmed.value = false;
});
watch(status, () => {
    confirmed.value = false;
});
// A start in the past can only be saved as an already-started rental, so
// switch the entry type for the admin instead of failing on submit.
const startedInPast = computed(() =>
    rentalStartHasPassed(props.startsOn, props.pickupTime),
);
let switchedAutomatically = false;
watch(
    startedInPast,
    (past) => {
        if (past && mode.value === 'standard') {
            mode.value = 'historical';
            switchedAutomatically = true;
        } else if (
            !past &&
            switchedAutomatically &&
            mode.value === 'historical'
        ) {
            mode.value = 'standard';
            switchedAutomatically = false;
        }
    },
    { immediate: true },
);
</script>
<template>
    <fieldset class="space-y-4 rounded-lg border p-4" data-admin-entry-mode>
        <legend class="px-1 font-medium">{{ t('Booking entry') }}</legend>
        <label class="block text-sm" :for="id + '-mode'"
            >{{ t('Entry type') }}
            <AdminSelect
                :id="id + '-mode'"
                v-model="mode"
                class="mt-2"
                :options="[
                    { value: 'standard', label: t('New reservation') },
                    {
                        value: 'historical',
                        label: t('Already issued or completed rental'),
                    },
                ]"
            />
        </label>
        <p
            v-if="startedInPast"
            class="rounded-md border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-sm"
            data-started-in-past-hint
        >
            {{
                t(
                    'The start date is already in the past, so this is recorded as an already-started rental. Choose Active if the customer still has the vehicle, or Completed if it was returned, then add a reason and tick the confirmation.',
                )
            }}
        </p>
        <InputError :message="errors.entry_mode" />
        <label class="block text-sm" :for="id + '-status'"
            >{{ t('Initial status') }}
            <AdminSelect
                :id="id + '-status'"
                v-model="status"
                class="mt-2"
                :style="
                    timelineColorStyle(
                        statusColors?.[status as TimelineOccupancyStatus],
                    )
                "
                :options="
                    mode === 'historical'
                        ? [
                              { value: 'active', label: t('Active') },
                              { value: 'completed', label: t('Completed') },
                          ]
                        : [
                              { value: 'approved', label: t('Approved') },
                              { value: 'pending', label: t('Pending review') },
                          ]
                "
            />
        </label>
        <InputError :message="errors.initial_status" />
        <template v-if="mode === 'historical'">
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'Record what actually happened. This entry does not mark a payment as received or send past reminders.',
                    )
                }}
            </p>
            <label class="block text-sm" :for="id + '-reason'"
                >{{ t('Reason for historical entry') }}
                <textarea
                    :id="id + '-reason'"
                    v-model="reason"
                    class="admin-textarea mt-2"
                    rows="2"
                    maxlength="1000"
                    required
                />
            </label>
            <InputError :message="errors.historical_reason" />
            <label class="flex items-start gap-3 text-sm"
                ><input
                    v-model="confirmed"
                    type="checkbox"
                    class="mt-1 size-4 accent-primary"
                    required
                />
                {{
                    status === 'completed'
                        ? t(
                              'I confirm the vehicle was actually returned and this rental is finished.',
                          )
                        : t(
                              'I confirm the vehicle was already handed over to the customer.',
                          )
                }}
            </label>
            <InputError :message="errors.historical_confirmed" />
        </template>
    </fieldset>
</template>
