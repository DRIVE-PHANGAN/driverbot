<script setup lang="ts">
import {
    Check,
    ClipboardCopy,
    Copy,
    Download,
    ImageIcon,
    Share2,
    X,
} from '@lucide/vue';
import { encode } from 'uqr';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { useLocale } from '@/composables/useLocale';
import {
    drawShareCard,
    SHARE_CARD_WIDTH,
    sameOriginPath,
    shareCardData,
    shareText,
} from '@/lib/bookingShareCard';
import type { ShareCardBooking, ShareCardLocale } from '@/lib/bookingShareCard';

const props = defineProps<{
    booking: ShareCardBooking & { vehicle_photo_url: string | null };
    whatsappUrl: string | null;
    telegramUrl?: string | null;
    mapsUrl?: string | null;
}>();

const { t } = useLocale();
const LOGO = '/website/images/v2/brand-logo-2x.webp';
// The owner's Google Maps QR of the new Ban Tai office (with the dinosaur).
const OFFICE_QR = '/website/images/v2/office-maps-qr.png';
// The saved picture is 3× (1080 px wide); the preview matches the screen so it stays sharp.
const EXPORT_SCALE = 3;
const cardLocale = ref<ShareCardLocale>('en');
const canvas = ref<HTMLCanvasElement | null>(null);
const busy = ref(false);
const message = ref<string | null>(null);
const canShareFiles = ref(false);
const copied = ref(false);
const pictureCopied = ref(false);
const canCopyPicture = ref(false);
// The card opened large on click.
const openedUrl = ref<string | null>(null);

const data = computed(() =>
    shareCardData(props.booking, cardLocale.value, props.whatsappUrl, {
        telegram: props.telegramUrl,
        maps: props.mapsUrl,
    }),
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
let officeQr: HTMLImageElement | null = null;
let loaded = false;
let observer: ResizeObserver | null = null;

async function loadImages(): Promise<void> {
    if (loaded) {
        return;
    }

    [photo, logo, officeQr] = await Promise.all([
        loadImage(
            sameOriginPath(
                props.booking.vehicle_photo_url,
                window.location.origin,
            ),
        ),
        loadImage(LOGO),
        loadImage(OFFICE_QR),
    ]);
    loaded = true;
}

function paint(target: HTMLCanvasElement, scale: number): void {
    const images = { photo, logo, qr: officeQr };
    const qr = data.value.qrUrl
        ? encode(data.value.qrUrl, { ecc: 'M', border: 0 }).data
        : null;
    // First pass measures the height; second pass draws at the wanted resolution.
    const measure = document.createElement('canvas').getContext('2d');
    const height = measure
        ? drawShareCard(measure, data.value, images, qr, 2000)
        : 700;
    target.width = Math.round(SHARE_CARD_WIDTH * scale);
    target.height = Math.ceil(height * scale);
    const ctx = target.getContext('2d');

    if (!ctx) {
        return;
    }

    ctx.setTransform(scale, 0, 0, scale, 0, 0);
    ctx.imageSmoothingEnabled = true;
    ctx.imageSmoothingQuality = 'high';
    ctx.clearRect(0, 0, SHARE_CARD_WIDTH, height);
    drawShareCard(ctx, data.value, images, qr, height);
}

async function render(): Promise<void> {
    const target = canvas.value;

    if (!target) {
        return;
    }

    await loadImages();
    const cssWidth = target.clientWidth || SHARE_CARD_WIDTH;
    const scale = Math.min(
        EXPORT_SCALE,
        Math.max(
            1,
            (cssWidth * (window.devicePixelRatio || 1)) / SHARE_CARD_WIDTH,
        ),
    );
    paint(target, scale);
}

async function toBlob(): Promise<Blob | null> {
    await loadImages();
    const picture = document.createElement('canvas');
    paint(picture, EXPORT_SCALE);

    return new Promise((resolve) => {
        try {
            picture.toBlob((blob) => resolve(blob), 'image/png');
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

    // Phones: a download opens the picture as a file (iPhone: "Open in…"). The
    // share sheet with only the picture offers "Save Image", straight to Photos.
    if (canShareFiles.value) {
        try {
            await navigator.share({
                files: [
                    new File([blob], fileName.value, { type: 'image/png' }),
                ],
            });

            return;
        } catch (error) {
            if ((error as DOMException)?.name === 'AbortError') {
                return;
            }
        }
    }

    saveFile(blob);
}

function saveFile(blob: Blob): void {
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
        await navigator.share({
            files: [file],
            title: data.value.vehicle,
            text: shareText(data.value),
        });
    } catch (error) {
        if ((error as DOMException)?.name !== 'AbortError') {
            saveFile(blob);
        }
    }
}

/**
 * Telegram Desktop is not in the Windows share list: copy the picture and paste it
 * into any chat with Ctrl+V.
 */
async function copyPicture(): Promise<void> {
    message.value = null;
    busy.value = true;

    try {
        // Safari needs the promise handed to ClipboardItem directly.
        await navigator.clipboard.write([
            new ClipboardItem({
                'image/png': toBlob().then((blob) => {
                    if (!blob) {
                        throw new Error('no picture');
                    }

                    return blob;
                }),
            }),
        ]);
        pictureCopied.value = true;
        setTimeout(() => (pictureCopied.value = false), 2500);
    } catch {
        message.value = t('Could not copy the picture. Save it instead.');
    } finally {
        busy.value = false;
    }
}

async function openLarge(): Promise<void> {
    const blob = await toBlob();

    if (!blob) {
        message.value = t('Could not prepare the picture. Try again.');

        return;
    }

    openedUrl.value = URL.createObjectURL(blob);
}

function closeLarge(): void {
    if (openedUrl.value) {
        URL.revokeObjectURL(openedUrl.value);
    }

    openedUrl.value = null;
}

function onKey(event: KeyboardEvent): void {
    if (event.key === 'Escape' && openedUrl.value) {
        closeLarge();
    }
}

// Links cannot be clicked in a picture: copy them as text to paste next to it.
async function copyLinks(): Promise<void> {
    message.value = null;

    try {
        await navigator.clipboard.writeText(shareText(data.value));
        copied.value = true;
        setTimeout(() => (copied.value = false), 2000);
    } catch {
        message.value = t(
            'Could not copy. Select the text and copy it by hand.',
        );
    }
}

onMounted(() => {
    window.addEventListener('keydown', onKey);
    canCopyPicture.value =
        typeof ClipboardItem !== 'undefined' &&
        typeof navigator.clipboard?.write === 'function';
    canShareFiles.value =
        typeof navigator !== 'undefined' &&
        typeof navigator.canShare === 'function' &&
        navigator.canShare({
            files: [new File([''], 'card.png', { type: 'image/png' })],
        });
    void render();

    if (typeof ResizeObserver !== 'undefined' && canvas.value) {
        let lastWidth = 0;
        observer = new ResizeObserver(() => {
            const width = canvas.value?.clientWidth ?? 0;

            if (width && width !== lastWidth) {
                lastWidth = width;
                void render();
            }
        });
        observer.observe(canvas.value);
    }
});

onBeforeUnmount(() => {
    observer?.disconnect();
    window.removeEventListener('keydown', onKey);
    closeLarge();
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
        <button
            type="button"
            class="mx-auto block w-full max-w-[340px] cursor-zoom-in rounded-[22px]"
            :title="t('Open the card large')"
            data-booking-share-open
            @click="openLarge"
        >
            <canvas
                ref="canvas"
                class="block h-auto w-full rounded-[22px] shadow-lg"
                role="img"
                :aria-label="`${data.vehicle}, ${data.customer}, ${data.start} – ${data.end}`"
                data-booking-share-canvas
            />
        </button>
        <div class="mt-3 grid grid-cols-2 gap-2">
            <Button
                type="button"
                variant="outline"
                :disabled="busy"
                data-booking-share-download
                @click="download"
            >
                <Download class="size-4" />
                {{ canShareFiles ? t('Save to Photos') : t('Save picture') }}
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
        <Button
            v-if="canCopyPicture"
            type="button"
            variant="outline"
            class="mt-2 w-full"
            :disabled="busy"
            data-booking-share-copy-picture
            @click="copyPicture"
        >
            <Check v-if="pictureCopied" class="size-4" />
            <ClipboardCopy v-else class="size-4" />
            {{
                pictureCopied
                    ? t('Picture copied: paste it in Telegram with Ctrl+V')
                    : t('Copy picture (for Telegram)')
            }}
        </Button>
        <Button
            type="button"
            variant="ghost"
            size="sm"
            class="mt-2 w-full"
            data-booking-share-copy
            @click="copyLinks"
        >
            <Check v-if="copied" class="size-4" />
            <Copy v-else class="size-4" />
            {{ copied ? t('Copied') : t('Copy text with links') }}
        </Button>
        <p v-if="message" class="mt-2 text-sm text-destructive" role="alert">
            {{ message }}
        </p>
        <Teleport to="body">
            <div
                v-if="openedUrl"
                class="fixed inset-0 z-50 flex flex-col items-center justify-center gap-4 bg-black/85 p-4"
                role="dialog"
                aria-modal="true"
                :aria-label="t('Card for the customer')"
                data-booking-share-large
                @click.self="closeLarge"
            >
                <img
                    :src="openedUrl"
                    :alt="data.vehicle"
                    class="max-h-[85vh] w-auto max-w-full rounded-[22px] shadow-2xl"
                />
                <p v-if="canShareFiles" class="text-xs text-white/70">
                    {{ t('Or press and hold the picture to save it') }}
                </p>
                <div class="flex flex-wrap justify-center gap-2">
                    <Button
                        v-if="canCopyPicture"
                        type="button"
                        :disabled="busy"
                        @click="copyPicture"
                    >
                        <Check v-if="pictureCopied" class="size-4" />
                        <ClipboardCopy v-else class="size-4" />
                        {{
                            pictureCopied
                                ? t('Copied')
                                : t('Copy picture (for Telegram)')
                        }}
                    </Button>
                    <Button
                        type="button"
                        variant="secondary"
                        :disabled="busy"
                        @click="download"
                    >
                        <Download class="size-4" />{{
                            canShareFiles
                                ? t('Save to Photos')
                                : t('Save picture')
                        }}
                    </Button>
                    <Button
                        type="button"
                        variant="secondary"
                        @click="closeLarge"
                    >
                        <X class="size-4" />{{ t('Close') }}
                    </Button>
                </div>
            </div>
        </Teleport>
    </div>
</template>
