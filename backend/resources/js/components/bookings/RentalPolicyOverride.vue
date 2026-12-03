<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { useLocale } from '@/composables/useLocale';

defineProps<{ id: string; error?: string }>();
const enabled = defineModel<boolean>('enabled', { required: true });
const reason = defineModel<string>('reason', { required: true });
const { t } = useLocale();
</script>

<template>
    <div class="rounded-lg border p-4">
        <label :for="id" class="flex items-start gap-3 text-sm font-medium">
            <input
                :id="id"
                v-model="enabled"
                type="checkbox"
                class="mt-0.5 size-4 accent-primary"
            />
            {{ t('Owner exception to rental rules') }}
        </label>
        <p :id="`${id}_help`" class="mt-2 text-sm text-muted-foreground">
            {{
                t(
                    'Allow an earlier start or a shorter rental. The reason is saved in audit history.',
                )
            }}
        </p>
        <Transition name="policy-reason">
            <div v-if="enabled" class="mt-3">
                <label :for="`${id}_reason`" class="text-sm font-medium">{{
                    t('Exception reason')
                }}</label>
                <textarea
                    :id="`${id}_reason`"
                    v-model="reason"
                    class="admin-textarea mt-2"
                    rows="3"
                    required
                    maxlength="1000"
                    :aria-describedby="`${id}_help ${id}_error`"
                    :aria-invalid="Boolean(error)"
                />
            </div>
        </Transition>
        <InputError :id="`${id}_error`" class="mt-1" :message="error" />
    </div>
</template>

<style scoped>
.policy-reason-enter-active,
.policy-reason-leave-active {
    transition:
        opacity 350ms ease,
        transform 350ms ease;
}
.policy-reason-enter-from,
.policy-reason-leave-to {
    opacity: 0;
    transform: translateY(-4px);
}
@media (prefers-reduced-motion: reduce) {
    .policy-reason-enter-active,
    .policy-reason-leave-active {
        transition: none;
    }
}
</style>
