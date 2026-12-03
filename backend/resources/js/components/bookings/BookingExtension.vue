<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import AdminDateInput from '@/components/AdminDateInput.vue';
import InputError from '@/components/InputError.vue';
import BookingDailyAverage from '@/components/bookings/BookingDailyAverage.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';
import { useLocale } from '@/composables/useLocale';
import { formatMoney } from '@/lib/bookings';
import type { BookingExtensionContext } from '@/types';
const props = defineProps<{
    booking: {
        public_id: string;
        actions: { extend?: boolean };
        extension_context?: BookingExtensionContext | null;
    };
}>();
const { t } = useLocale();
const { canExtendBookings } = useAdminCapabilities();
const open = ref(false);
const captured = ref<BookingExtensionContext | null>(null);
const observedPropState = ref<string | null>(null);
const form = useForm({
    idempotency_key: '',
    expected_state: '',
    expected_price_snapshot_id: 0,
    expected_price_snapshot_version: 0,
    ends_on: '',
    return_time: '',
    surcharge: '' as string | number,
    reason: '',
});
type Preview = BookingExtensionContext & {
    available: boolean;
    suggested_surcharge: number | null;
    proposed: {
        ends_on: string;
        return_time: string | null;
        total_days: number;
        added_days: number;
    };
};
const preview = ref<Preview | null>(null);
const previewError = ref('');
const loading = ref(false);
let generation = 0;
let controller: AbortController | undefined;
const extra = computed(() => {
    const value = String(form.surcharge ?? '').trim();
    const amount = Number(value);

    return value !== '' &&
        Number.isSafeInteger(amount) &&
        amount >= 0 &&
        amount <= 99999999
        ? amount
        : null;
});
const newTotal = computed(() =>
    captured.value && extra.value !== null
        ? Number(captured.value.base_snapshot.final_total) + extra.value
        : null,
);
const unchangedReturn = computed(
    () =>
        !!captured.value &&
        form.ends_on === captured.value.previous.ends_on &&
        form.return_time === (captured.value.previous.return_time ?? ''),
);
const changed = computed(
    () =>
        !!captured.value &&
        (props.booking.extension_context?.expected_state ?? null) !==
            observedPropState.value &&
        props.booking.extension_context?.expected_state !==
            captured.value.expected_state,
);
function capture(
    value: BookingExtensionContext,
    observedState = props.booking.extension_context?.expected_state ?? null,
): void {
    // Copy only primitive DTO fields; Inertia props may be Vue proxies, which structuredClone rejects.
    captured.value = {
        expected_state: value.expected_state,
        previous: {
            ends_on: value.previous.ends_on,
            return_time: value.previous.return_time,
            status: value.previous.status,
        },
        base_snapshot: {
            id: value.base_snapshot.id,
            version: value.base_snapshot.version,
            final_total: value.base_snapshot.final_total,
            total_days: value.base_snapshot.total_days,
            currency: value.base_snapshot.currency,
        },
    };
    observedPropState.value = observedState;
    form.expected_state = value.expected_state;
    form.expected_price_snapshot_id = value.base_snapshot.id;
    form.expected_price_snapshot_version = value.base_snapshot.version;
}
function begin(): void {
    if (!props.booking.extension_context) {
        return;
    }

    form.reset();
    form.clearErrors();
    capture(props.booking.extension_context);
    form.idempotency_key = crypto.randomUUID();
    form.ends_on = captured.value!.previous.ends_on;
    form.return_time = captured.value!.previous.return_time ?? '';
    preview.value = null;
    previewError.value = '';
    open.value = true;
    void quote();
}
async function quote(refresh = false): Promise<void> {
    const id = ++generation;
    controller?.abort();
    preview.value = null;
    previewError.value = '';
    loading.value = false;

    if (
        !open.value ||
        !captured.value ||
        !form.ends_on ||
        unchangedReturn.value
    ) {
        return;
    }

    const request = new AbortController();
    controller = request;
    loading.value = true;
    const propStateAtRequest =
        props.booking.extension_context?.expected_state ?? null;
    const params = new URLSearchParams({
        ends_on: form.ends_on,
        return_time: form.return_time,
    });

    if (!refresh) {
        params.set('expected_state', captured.value.expected_state);
    }

    try {
        const response = await fetch(
            `/bookings/${props.booking.public_id}/extension-quote?${params}`,
            { headers: { Accept: 'application/json' }, signal: request.signal },
        );
        const body = await response.json();

        if (id !== generation || request.signal.aborted) {
            return;
        }

        if (!response.ok) {
            previewError.value = t(
                body.error?.message ??
                    body.message ??
                    'Extension could not be calculated.',
            );

            return;
        }

        const value = body.data as Preview;

        if (refresh) {
            capture(value, propStateAtRequest);
            form.idempotency_key = crypto.randomUUID();
        }

        if (
            value.expected_state !== captured.value.expected_state ||
            value.base_snapshot.id !== captured.value.base_snapshot.id ||
            value.base_snapshot.version !== captured.value.base_snapshot.version
        ) {
            previewError.value = t(
                'The booking changed. Refresh and review the extension before saving.',
            );

            return;
        }

        preview.value = value;
    } catch {
        if (id === generation && !request.signal.aborted) {
            previewError.value = t(
                'Extension preview is unavailable. Your entered values are retained.',
            );
        }
    } finally {
        if (id === generation) {
            loading.value = false;
        }
    }
}
watch(
    () => [form.ends_on, form.return_time],
    () => {
        if (open.value) {
            void quote();
        }
    },
    { flush: 'sync' },
);
watch(open, (value) => {
    if (!value) {
        generation++;
        controller?.abort();
        loading.value = false;
    }
});
onBeforeUnmount(() => {
    generation++;
    controller?.abort();
});
function submit(): void {
    if (
        !open.value ||
        !captured.value ||
        form.processing ||
        loading.value ||
        changed.value ||
        extra.value === null ||
        preview.value?.available !== true
    ) {
        return;
    }

    form.reason = form.reason.trim();
    form.post(`/bookings/${props.booking.public_id}/extensions`, {
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
        },
    });
}
</script>
<template>
    <Button
        v-if="canExtendBookings && booking.actions.extend"
        type="button"
        variant="outline"
        :disabled="!booking.extension_context"
        @click="begin"
        data-extend-booking
        >{{ t('Extend rental') }}</Button
    >
    <Dialog v-model:open="open"
        ><DialogContent
            viewport-scroll
            class="duration-[350ms] motion-reduce:animate-none"
            ><DialogHeader
                ><DialogTitle>{{ t('Extend rental') }}</DialogTitle
                ><DialogDescription>{{
                    t(
                        'Keep the agreed rental price and add a separate surcharge. Payments are not changed.',
                    )
                }}</DialogDescription></DialogHeader
            >
            <form
                v-if="captured"
                class="min-w-0 space-y-4"
                @submit.prevent="submit"
                data-extension-form
            >
                <p v-if="changed" role="alert" class="text-sm text-amber-700">
                    {{
                        t(
                            'The booking changed. Refresh and review the extension before saving.',
                        )
                    }}
                </p>
                <div class="grid gap-4 sm:grid-cols-2">
                    <label class="min-w-0 text-sm" for="extension-end"
                        >{{ t('New return date')
                        }}<AdminDateInput
                            id="extension-end"
                            v-model="form.ends_on"
                            :min="captured.previous.ends_on"
                            class="mt-2" /><InputError
                            :message="form.errors.ends_on" /></label
                    ><label class="min-w-0 text-sm" for="extension-time"
                        >{{ t('Return time')
                        }}<Input
                            id="extension-time"
                            v-model="form.return_time"
                            type="time"
                            class="mt-2" /><InputError
                            :message="form.errors.return_time"
                    /></label>
                </div>
                <label class="block text-sm" for="extension-surcharge"
                    >{{ t('Agreed surcharge, THB')
                    }}<Input
                        id="extension-surcharge"
                        v-model="form.surcharge"
                        type="number"
                        min="0"
                        max="99999999"
                        step="1"
                        required
                        class="mt-2" /><InputError
                        :message="form.errors.surcharge"
                /></label>
                <p
                    v-if="unchangedReturn && !loading"
                    class="text-sm text-muted-foreground"
                >
                    {{
                        t(
                            'Choose a later return date or time to preview the extension.',
                        )
                    }}
                </p>
                <p v-if="loading" role="status" class="text-sm">
                    {{ t('Calculating') }}
                </p>
                <Button
                    v-if="preview?.suggested_surcharge != null"
                    class="h-auto min-h-9 max-w-full min-w-0 whitespace-normal"
                    type="button"
                    variant="outline"
                    @click="
                        form.surcharge = String(preview.suggested_surcharge)
                    "
                    >{{
                        t('Use suggested surcharge: :amount', {
                            amount: formatMoney(
                                preview.suggested_surcharge,
                                captured.base_snapshot.currency,
                            ),
                        })
                    }}</Button
                >
                <p v-else-if="preview" class="text-sm text-muted-foreground">
                    {{
                        t(
                            'Enter the agreed surcharge. No automatic amount is selected.',
                        )
                    }}
                </p>
                <dl
                    class="grid min-w-0 grid-cols-2 gap-2 rounded-lg border p-3 text-sm [&>dd]:min-w-0 [&>dd]:break-words [&>dt]:min-w-0 [&>dt]:break-words"
                    data-extension-price
                >
                    <dt>{{ t('Previously agreed total') }}</dt>
                    <dd>
                        {{
                            formatMoney(
                                captured.base_snapshot.final_total,
                                captured.base_snapshot.currency,
                            )
                        }}
                    </dd>
                    <dt>{{ t('Agreed surcharge') }}</dt>
                    <dd>
                        {{
                            extra === null
                                ? t('Not set')
                                : formatMoney(
                                      extra,
                                      captured.base_snapshot.currency,
                                  )
                        }}
                    </dd>
                    <dt class="font-semibold">{{ t('New rental total') }}</dt>
                    <dd class="font-semibold">
                        {{
                            newTotal === null
                                ? t('Not set')
                                : formatMoney(
                                      newTotal,
                                      captured.base_snapshot.currency,
                                  )
                        }}
                    </dd>
                </dl>
                <BookingDailyAverage
                    v-if="preview"
                    :total="newTotal"
                    :days="preview.proposed.total_days"
                    :currency="captured.base_snapshot.currency"
                />
                <p v-if="preview" class="text-sm">
                    {{
                        t('Added rental days: :count', {
                            count: preview.proposed.added_days,
                        })
                    }}
                </p>
                <p
                    v-if="preview && !preview.available"
                    role="alert"
                    class="text-sm text-destructive"
                >
                    {{ t('Vehicle is unavailable for this extension.') }}
                </p>
                <p
                    v-if="previewError"
                    role="alert"
                    class="text-sm text-destructive"
                >
                    {{ previewError }}
                </p>
                <label class="block text-sm" for="extension-reason"
                    >{{ t('Reason')
                    }}<textarea
                        id="extension-reason"
                        v-model="form.reason"
                        class="admin-textarea mt-2"
                        rows="3"
                        maxlength="1000"
                        required /><InputError :message="form.errors.reason"
                /></label>
                <ul
                    v-if="Object.keys(form.errors).length"
                    role="alert"
                    class="text-sm text-destructive"
                >
                    <li v-for="(message, field) in form.errors" :key="field">
                        {{ message }}
                    </li>
                </ul>
                <DialogFooter
                    class="min-w-0 flex-col sm:flex-col"
                    data-extension-actions
                    ><Button
                        class="h-auto min-h-9 w-full min-w-0 whitespace-normal"
                        data-extension-refresh
                        type="button"
                        variant="outline"
                        :disabled="loading || form.processing"
                        @click="quote(true)"
                        >{{ t('Refresh and review current booking') }}</Button
                    >
                    <div
                        class="flex min-w-0 flex-wrap justify-end gap-2"
                        data-extension-save-actions
                    >
                        <Button
                            class="h-auto min-h-9 max-w-full min-w-0 whitespace-normal"
                            type="button"
                            variant="outline"
                            :disabled="form.processing"
                            @click="open = false"
                            >{{ t('Cancel') }}</Button
                        ><Button
                            class="h-auto min-h-9 max-w-full min-w-0 whitespace-normal"
                            type="submit"
                            :disabled="
                                form.processing ||
                                loading ||
                                changed ||
                                extra === null ||
                                !preview?.available
                            "
                            >{{ t('Save extension') }}</Button
                        >
                    </div></DialogFooter
                >
            </form>
        </DialogContent></Dialog
    >
</template>
