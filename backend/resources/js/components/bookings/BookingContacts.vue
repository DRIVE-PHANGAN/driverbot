<script setup lang="ts">
import { computed } from 'vue';
import { useLocale } from '@/composables/useLocale';
import type { BookingListItem } from '@/types';

const props = defineProps<{ customer: BookingListItem['customer'] }>();
const { t } = useLocale();
const labels: Record<string, string> = {
    phone: 'Phone',
    email: 'Email',
    whatsapp: 'WhatsApp',
    telegram_username: 'Telegram',
};
const sources: Record<string, string> = {
    booking: 'Booking correction',
    booking_snapshot: 'Submitted with request',
    customer_profile: 'Customer profile',
};
const contacts = computed<NonNullable<BookingListItem['customer']['contacts']>>(
    () =>
        props.customer.contacts ?? [
            ...(props.customer.phone
                ? [
                      {
                          type: 'phone',
                          value: props.customer.phone,
                          verified: false,
                      },
                  ]
                : []),
            ...(props.customer.telegram
                ? [
                      {
                          type: 'telegram_username',
                          value: props.customer.telegram,
                          verified: false,
                      },
                  ]
                : []),
        ],
);
</script>

<template>
    <div class="space-y-3">
        <p v-if="customer.preferred_contact_channel" class="text-sm">
            <span class="text-muted-foreground"
                >{{ t('Preferred contact channel') }}: </span
            >{{
                t(
                    labels[customer.preferred_contact_channel] ??
                        customer.preferred_contact_channel,
                )
            }}
        </p>
        <dl class="space-y-3">
            <div
                v-for="(contact, index) in contacts"
                :key="`${contact.type}-${index}`"
            >
                <dt class="text-sm text-muted-foreground">
                    {{ t(labels[contact.type] ?? contact.type) }}
                </dt>
                <dd class="break-words">
                    <a
                        v-if="contact.type === 'phone'"
                        :href="`tel:${contact.value}`"
                        class="hover:underline"
                        >{{ contact.value }}</a
                    ><template v-else>{{ contact.value }}</template>
                </dd>
                <dd class="mt-1 text-xs text-muted-foreground">
                    {{
                        t(
                            contact.verified
                                ? 'Verified contact'
                                : 'Contact not verified',
                        )
                    }}<span v-if="contact.source">
                        ·
                        {{
                            t(
                                sources[contact.source] ??
                                    'Contact source not recorded',
                            )
                        }}</span
                    >
                </dd>
            </div>
        </dl>
    </div>
</template>
