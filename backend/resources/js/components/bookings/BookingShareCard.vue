<script setup lang="ts">
import { Download, ImageIcon, Share2 } from '@lucide/vue';
import { encode } from 'uqr';
import { computed, onMounted, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { useLocale } from '@/composables/useLocale';
import {
    drawShareCard,
    SHARE_CARD_WIDTH,
    sameOriginPath,
    shareCardData,
} from '@/lib/bookingShareCard';
import type { ShareCardBooking, ShareCardLocale } from '@/lib/bookingShareCard';

const props = defineProps<{
    booking: ShareCardBooking & { vehicle_photo_url: string | null };
    whatsappUrl: string | null;
}>();

const { t } = useLocale();
const LOGO = '/website/images/v2/brand-logo-2x.webp';
const SCALE = 3;
const cardLocale = ref<ShareCardLocale>('en');
const canvas = ref<HTMLCanvasElement | null>(null);
const busy = ref(false);
const message = ref<string | null>(null);
const canShareFiles = ref(false);

const data = computed(() =>
    shareCardData(props.booking, cardLocale.value, props.whatsappUrl),
);
const fileName = computed(
    () => `drive-phangan-booking-${props.booking.public_id}.png`,
);

function loadImage(src: string | null): Promise<HTMLImageElement | null> {
    return new Promise((resolve) => {
        if (!src) {
            resolve(null);

            return;
        }

        const image = new Image();
        image.decoding = 'async';
        image.onload = () => resolve(image);
        image.onerror = () => resolve(null);
        image.src = src;
    });
}

let photo: HTMLImageElement | null = null;
let logo: HTMLImageElement | null = null;
let loaded = false;

async function render(): Promise<void> {
    const target = canvas.value;

    if (!target) {
        return;
    }

    if (!loaded) {
        [photo, logo] = await Promise.all([
            loadImage(
                sameOriginPath(
                    props.booking.vehicle_photo_url,
                    window.location.origin,
                ),
            ),
            loadImage(LOGO),
        ]);
        loaded = true;
    }

    const qr = data.value.qrUrl
        ? encode(data.value.qrUrl, { ecc: 'M', border: 0 }).data
        : null;
    const images = { photo, logo };
    // First pass measures the height; second pass draws at full resolution.
    const measure = document.createElement('canvas').getContext('2d');
    const height = measure
        ? drawShareCard(measure, data.value, images, qr, 2000)
        : 700;
    target.width = SHARE_CARD_WIDTH * SCALE;
    target.height = Math.ceil(height * SCALE);
    const ctx = target.getContext('2d');

    if (!ctx) {
        return;
    }

    ctx.setTransform(SCALE, 0, 0, SCALE, 0, 0);
    ctx.clearRect(0, 0, SHARE_CARD_WIDTH, height);
    drawShareCard(ctx, data.value, images, qr, height);
}

function toBlob(): Promise<Blob | null> {
    return new Promise((resolve) => {
        if (!canvas.value) {
            resolve(null);

            return;
        }

        try {
            canvas.value.toBlob((blob) => resolve(blob), 'image/png');
        } catch {
            resolve(null);
        }
    });
}

async function download(): Promise<void> {
    busy.value = true;
    message.value = null;
    const blob = await toBlob();
    busy.value = false;

    if (!blob) {
        message.value = t('Could not prepare the picture. Try again.');

        return;
    }

    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = fileName.value;
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 4000);
}

async function share(): Promise<void> {
    busy.value = true;
    message.value = null;
    const blob = await toBlob();
    busy.value = false;

    if (!blob) {
        message.value = t('Could not prepare the picture. Try again.');

        return;
    }

    const file = new File([blob], fileName.value, { type: 'image/png' });

    try {
        await navigator.share({ files: [file], title: data.value.vehicle });
    } catch (error) {
        if ((error as DOMException)?.name !== 'AbortError') {
            await download();
        }
    }
}

onMounted(() => {
    canShareFiles.value =
        typeof navigator !== 'undefined' &&
        typeof navigator.canShare === 'function' &&
        navigator.canShare({
            files: [new File([''], 'card.png', { type: 'image/png' })],
        });
    void render();
});

watch(data, () => void render(), { deep: true });
</script>

<template>
    <div data-booking-share-card>
        <div class="mb-3 flex items-center justify-between gap-2">
            <div class="flex items-center gap-2">
                <ImageIcon class="size-5 text-muted-foreground" />
                <h2 class="font-semibold">{{ t('Card for the customer') }}</h2>
            </div>
            <div
                class="inline-flex rounded-md border p-0.5 text-xs"
                role="group"
                :aria-label="t('Card language')"
            >
                <button
                    v-for="option in ['en', 'ru'] as const"
                    :key="option"
                    type="button"
                    class="rounded px-2 py-1 font-medium uppercase transition-colors"
                    :class="
                        cardLocale === option
                            ? 'bg-primary text-primary-foreground'
                            : 'text-muted-foreground hover:text-foreground'
                    "
                    :aria-pressed="cardLocale === option"
                    @click="cardLocale = option"
                >
                    {{ option }}
                </button>
            </div>
        </div>
        <canvas
            ref="canvas"
            class="mx-auto block h-auto w-full max-w-[340px] rounded-[22px] shadow-lg"
            role="img"
            :aria-label="`${data.vehicle}, ${data.customer}, ${data.start} – ${data.end}`"
            data-booking-share-canvas
        />
        <div class="mt-3 grid grid-cols-2 gap-2">
            <Button
                type="button"
                variant="outline"
                :disabled="busy"
                data-booking-share-download
                @click="download"
            >
                <Download class="size-4" />
                {{ t('Save picture') }}
            </Button>
            <Button
                type="button"
                :disabled="busy || !canShareFiles"
                :title="
                    canShareFiles
                        ? undefined
                        : t(
                              'Sharing works on a phone; on a computer, save the picture',
                          )
                "
                data-booking-share-send
                @click="share"
            >
                <Share2 class="size-4" />
                {{ t('Share') }}
            </Button>
        </div>
        <p v-if="message" class="mt-2 text-sm text-destructive" role="alert">
            {{ message }}
        </p>
    </div>
</template>
