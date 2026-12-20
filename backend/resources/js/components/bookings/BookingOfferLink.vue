<script setup lang="ts">
import { Copy, Link2, MessageCircle, Send } from '@lucide/vue';
import { computed, ref } from 'vue';
import AdminSelect from '@/components/AdminSelect.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useLocale } from '@/composables/useLocale';
import { adminRequest } from '@/lib/adminRequest';
import { formatDateTime } from '@/lib/bookings';
import type { BookingDetail } from '@/types';

const props = defineProps<{ booking: BookingDetail }>();
const { t } = useLocale();

type OfferLocale = 'en' | 'ru' | 'uk';

const open = ref(false);
const locale = ref<OfferLocale>(initialLocale());
const loading = ref(false);
const error = ref('');
const copied = ref(false);
const link = ref<{ url: string; expires_at: string | null } | null>(null);

const languages: Array<{ value: OfferLocale; label: string }> = [
    { value: 'en', label: 'English' },
    { value: 'ru', label: 'Русский' },
    { value: 'uk', label: 'Українська' },
];

const messages: Record<OfferLocale, string> = {
    en: 'Hello! Your booking with Drive Phangan is ready. Please check the details and confirm it here:',
    ru: 'Здравствуйте! Ваше бронирование в Drive Phangan готово. Проверьте детали и подтвердите его по ссылке:',
    uk: 'Вітаємо! Ваше бронювання в Drive Phangan готове. Перевірте деталі та підтвердьте його за посиланням:',
};

function initialLocale(): OfferLocale {
    const preferred = navigator.language?.slice(0, 2);

    return preferred === 'ru' ? 'ru' : preferred === 'uk' ? 'uk' : 'en';
}

const whatsappNumber = computed(() => {
    const contacts = props.booking.customer.contacts ?? [];
    const value =
        contacts.find((contact) => contact.type === 'whatsapp')?.value ??
        props.booking.customer.phone ??
        '';
    const digits = value.replace(/\D/g, '');

    return digits.length >= 8 && digits.length <= 15 ? digits : null;
});

const text = computed(() =>
    link.value ? `${messages[locale.value]}\n${link.value.url}` : '',
);
const telegramUrl = computed(() =>
    link.value
        ? `https://t.me/share/url?url=${encodeURIComponent(link.value.url)}&text=${encodeURIComponent(messages[locale.value])}`
        : null,
);
const whatsappUrl = computed(() =>
    link.value
        ? `https://wa.me/${whatsappNumber.value ?? ''}?text=${encodeURIComponent(text.value)}`
        : null,
);

function selectLocale(value: unknown): void {
    if (value === 'en' || value === 'ru' || value === 'uk') {
        locale.value = value;
        link.value = null;
    }
}

function show(): void {
    link.value = null;
    error.value = '';
    copied.value = false;
    open.value = true;
}

async function create(): Promise<void> {
    loading.value = true;
    error.value = '';
    copied.value = false;

    try {
        const result = await adminRequest<{
            url: string;
            expires_at: string | null;
        }>(`/bookings/${props.booking.public_id}/offer-link`, 'POST', {
            locale: locale.value,
        });
        link.value = result.data;
    } catch (failure) {
        error.value = t((failure as Error).message);
    } finally {
        loading.value = false;
    }
}

async function copy(): Promise<void> {
    if (!link.value) {
        return;
    }

    try {
        await navigator.clipboard.writeText(text.value);
        copied.value = true;
    } catch {
        error.value = t('Copy the link manually.');
    }
}
</script>

<template>
    <Button variant="outline" data-offer-link-action @click="show">
        <Link2 />{{ t('Customer link') }}
    </Button>
    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-lg">
            <DialogHeader>
                <DialogTitle>{{ t('Link for the customer') }}</DialogTitle>
                <DialogDescription>
                    {{
                        t(
                            'The customer opens the link, checks the booking, accepts the rental terms and confirms. Until then the vehicle stays available to others.',
                        )
                    }}
                    <template v-if="booking.group">
                        {{ t('The link covers all bikes in this booking.') }}
                    </template>
                </DialogDescription>
            </DialogHeader>
            <div class="grid gap-4">
                <div class="grid gap-2">
                    <Label for="offer-link-locale">{{
                        t('Page language')
                    }}</Label>
                    <AdminSelect
                        id="offer-link-locale"
                        :model-value="locale"
                        :options="languages"
                        :disabled="loading"
                        @update:model-value="selectLocale"
                    />
                </div>
                <Button
                    v-if="!link"
                    :disabled="loading"
                    data-offer-link-create
                    @click="create"
                >
                    <Link2 />{{ t('Create link') }}
                </Button>
                <template v-else>
                    <div class="grid gap-2">
                        <Label for="offer-link-url">{{ t('Link') }}</Label>
                        <Input
                            id="offer-link-url"
                            :model-value="link.url"
                            readonly
                            data-offer-link-url
                            @focus="
                                ($event.target as HTMLInputElement).select()
                            "
                        />
                        <p
                            v-if="link.expires_at"
                            class="text-xs text-muted-foreground"
                        >
                            {{ t('Valid until') }}
                            {{ formatDateTime(link.expires_at) }}.
                            {{ t('A new link replaces the previous one.') }}
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Button as-child>
                            <a
                                :href="telegramUrl ?? '#'"
                                target="_blank"
                                rel="noopener noreferrer"
                                ><Send />Telegram</a
                            >
                        </Button>
                        <Button as-child variant="outline">
                            <a
                                :href="whatsappUrl ?? '#'"
                                target="_blank"
                                rel="noopener noreferrer"
                                ><MessageCircle />WhatsApp</a
                            >
                        </Button>
                        <Button variant="outline" @click="copy">
                            <Copy />{{ copied ? t('Copied') : t('Copy') }}
                        </Button>
                    </div>
                </template>
                <p v-if="error" role="alert" class="text-sm text-destructive">
                    {{ error }}
                </p>
            </div>
        </DialogContent>
    </Dialog>
</template>
