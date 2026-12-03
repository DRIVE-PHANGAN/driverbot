<script setup lang="ts">
import { watch } from 'vue';
import AdminSelect from '@/components/AdminSelect.vue';
import InputError from '@/components/InputError.vue';
import { useLocale } from '@/composables/useLocale';
import { timelineColorStyle } from '@/lib/timeline';
import type { TimelineOccupancyStatus, TimelineStatusColors } from '@/types';
const mode = defineModel<'standard' | 'historical'>('mode', { required: true });
const status = defineModel<string>('status', { required: true });
const reason = defineModel<string>('reason', { required: true });
const confirmed = defineModel<boolean>('confirmed', { required: true });
withDefaults(
    defineProps<{
        id: string;
        errors?: Record<string, string | undefined>;
        statusColors?: TimelineStatusColors;
    }>(),
    { errors: () => ({}) },
);
const { t } = useLocale();
watch(mode, (value) => {
    status.value = value === 'historical' ? 'active' : 'approved';
    confirmed.value = false;
});
watch(status, () => {
    confirmed.value = false;
});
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
