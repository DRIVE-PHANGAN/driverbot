<script setup lang="ts">
import type { BookingExtension } from '@/types';
import { useLocale } from '@/composables/useLocale';
import { formatMoney, formatDateTime, formatDate } from '@/lib/bookings';
defineProps<{ items: BookingExtension[] }>();
const { t } = useLocale();
</script>
<template>
    <section
        v-if="items.length"
        class="space-y-3 rounded-lg border p-4"
        data-extension-history
    >
        <h3 class="font-semibold">{{ t('Rental extensions') }}</h3>
        <article
            v-for="item in items"
            :key="item.id"
            class="space-y-2 border-t pt-3 text-sm"
        >
            <p class="font-semibold" data-extension-equation>
                {{ formatMoney(item.previous_total, item.currency) }} +
                {{ formatMoney(item.surcharge, item.currency) }} =
                {{ formatMoney(item.new_total, item.currency) }}
            </p>
            <p>
                {{
                    t(
                        'Previously agreed total + agreed surcharge = new rental total',
                    )
                }}
            </p>
            <p>
                {{ formatDate(item.previous_ends_on) }}
                {{ item.previous_return_time ?? t('Time not specified') }} →
                {{ formatDate(item.ends_on) }}
                {{ item.return_time ?? t('Time not specified') }}
            </p>
            <p>
                {{ t('Added rental days: :count', { count: item.added_days }) }}
            </p>
            <p>{{ item.reason }}</p>
            <p class="text-muted-foreground">
                {{ item.actor.name }} · {{ formatDateTime(item.created_at) }}
            </p>
        </article>
    </section>
</template>
