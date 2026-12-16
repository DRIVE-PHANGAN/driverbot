<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { watch } from 'vue';
import AdminDateInput from '@/components/AdminDateInput.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';
import { useLocale } from '@/composables/useLocale';
import type { TimelineBookingSelection, TimelineOccupancy } from '@/types';

const props = defineProps<{
    open: boolean;
    selection: TimelineBookingSelection | null;
    occupancy: TimelineOccupancy | null;
}>();
const emit = defineEmits<{ 'update:open': [open: boolean] }>();
const { t } = useLocale();
const { canDeleteRecords } = useAdminCapabilities();
const form = useForm({ vehicle_id: 0, starts_on: '', ends_on: '', label: '' });
watch(
    () => props.open,
    (open) => {
        if (!open || !props.selection) {
            return;
        }

        form.clearErrors();
        form.defaults({
            vehicle_id: props.selection.vehicleId,
            starts_on: props.selection.startsOn,
            ends_on: props.selection.endsOn,
            label: props.occupancy?.label ?? '',
        });
        form.reset();
    },
);
function submit(): void {
    if (props.occupancy) {
        form.delete(`/timeline/maintenance/${props.occupancy.id}`, {
            preserveScroll: true,
            onSuccess: () => emit('update:open', false),
        });
    } else {
        form.post('/timeline/maintenance', {
            preserveScroll: true,
            onSuccess: () => emit('update:open', false),
        });
    }
}
</script>

<template>
    <Dialog :open="open" @update:open="emit('update:open', $event)">
        <DialogContent viewport-scroll>
            <DialogHeader>
                <DialogTitle>{{
                    t(
                        occupancy
                            ? 'Remove maintenance block'
                            : 'Mark maintenance or breakdown',
                    )
                }}</DialogTitle>
                <DialogDescription
                    >{{ selection?.vehicleName }}.
                    {{
                        t(
                            'Both dates are included. Existing bookings stay visible; new conflicting bookings are blocked.',
                        )
                    }}</DialogDescription
                >
            </DialogHeader>
            <form class="space-y-4" @submit.prevent="submit">
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <Label for="maintenance-start">{{
                            t('Start date')
                        }}</Label
                        ><AdminDateInput
                            id="maintenance-start"
                            v-model="form.starts_on"
                            class="mt-2"
                            :disabled="form.processing || !!occupancy"
                        />
                    </div>
                    <div>
                        <Label for="maintenance-end">{{ t('End date') }}</Label
                        ><AdminDateInput
                            id="maintenance-end"
                            v-model="form.ends_on"
                            class="mt-2"
                            :disabled="form.processing || !!occupancy"
                        />
                    </div>
                </div>
                <div>
                    <Label for="maintenance-label">{{
                        t('Maintenance or breakdown note')
                    }}</Label
                    ><Input
                        id="maintenance-label"
                        v-model="form.label"
                        class="mt-2"
                        maxlength="255"
                        required
                        :disabled="form.processing || !!occupancy"
                    />
                </div>
                <div
                    v-if="form.hasErrors"
                    role="alert"
                    class="text-sm text-destructive"
                >
                    <p v-for="(message, field) in form.errors" :key="field">
                        {{ t(message ?? '') }}
                    </p>
                </div>
                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="form.processing"
                        @click="emit('update:open', false)"
                        >{{ t('Cancel') }}</Button
                    >
                    <Button
                        v-if="!occupancy || canDeleteRecords"
                        type="submit"
                        :variant="occupancy ? 'destructive' : 'default'"
                        :disabled="form.processing"
                        >{{
                            t(
                                occupancy
                                    ? 'Remove maintenance block'
                                    : 'Save maintenance block',
                            )
                        }}</Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
