<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import AdminDateInput from '@/components/AdminDateInput.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useLocale } from '@/composables/useLocale';

/*
 * The real return moment of a completed rental. "Complete" is often pressed
 * after the bike came back; that moment frees the bike for the next rental,
 * so the admin can set it to when the bike was actually returned.
 */
const props = defineProps<{
    completedAt: string;
    url: string;
}>();
const { t } = useLocale();

// completed_at comes in the business time zone: "2026-12-28T00:41:00+07:00".
const form = useForm({
    returned_on: props.completedAt.slice(0, 10),
    returned_time: props.completedAt.slice(11, 16),
});

function submit(): void {
    form.patch(props.url, { preserveScroll: true });
}
</script>

<template>
    <form
        class="mt-3 flex flex-wrap items-end gap-2"
        data-booking-return-time
        @submit.prevent="submit"
    >
        <label class="grid gap-1 text-xs text-muted-foreground">
            {{ t('Actually returned') }}
            <AdminDateInput
                v-model="form.returned_on"
                required
                class="h-9 w-40"
                :aria-label="t('Return date')"
            />
        </label>
        <Input
            v-model="form.returned_time"
            type="time"
            required
            class="h-9 w-28"
            :aria-label="t('Return time')"
        />
        <Button
            type="submit"
            size="sm"
            class="min-h-9"
            :disabled="form.processing || !form.isDirty"
            >{{ t('Save') }}</Button
        >
        <p class="w-full text-xs text-muted-foreground">
            {{
                t(
                    'Pressed "Complete" later than the bike came back? Set the real return: the bike is free for the next rental from that moment.',
                )
            }}
        </p>
        <InputError
            class="w-full"
            :message="form.errors.returned_time || form.errors.returned_on"
        />
    </form>
</template>
