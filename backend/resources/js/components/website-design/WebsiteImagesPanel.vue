<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { ImageUp, RotateCcw, Save, Upload, X } from '@lucide/vue';
import { computed, onUnmounted, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';
import { useLocale } from '@/composables/useLocale';
import {
    ACCEPTED_TYPES,
    coverCrop,
    FOOTER_PAGE_LABELS,
    fileProblem,
    focusFromPoint,
    SLOT_HINTS,
    SLOT_LABELS,
} from '@/lib/websiteImages';
import type {
    WebsiteImageSlot,
    WebsiteImagesConfig,
} from '@/lib/websiteImages';

const props = defineProps<{ images: WebsiteImagesConfig }>();
const emit = defineEmits<{ changed: [] }>();

const { locale } = useLocale();
// "Back to default" deletes the upload; partner accounts may not delete anything.
const { canDeleteRecords } = useAdminCapabilities();
const tr = (english: string, russian: string) =>
    locale.value === 'ru' ? russian : english;

const maxMb = computed(() => Math.round(props.images.maxBytes / 1024 / 1024));
// ---- replacing a picture
const editing = ref<WebsiteImageSlot | null>(null);
const chosen = ref<{ url: string; width: number; height: number } | null>(null);
const problem = ref('');
const confirmReset = ref<string | null>(null);
const upload = useForm<{
    image: File | null;
    focus_x: number;
    focus_y: number;
}>({ image: null, focus_x: 50, focus_y: 50 });

function slotLabel(key: string): string {
    return tr(...(SLOT_LABELS[key] ?? [key, key]));
}

function releasePreview(): void {
    if (chosen.value) {
        URL.revokeObjectURL(chosen.value.url);
    }

    chosen.value = null;
}

function cancel(): void {
    releasePreview();
    upload.reset();
    upload.clearErrors();
    problem.value = '';
}

/** Each slot has its own file field (a real <input>, so keyboards and screen readers reach it). */
function picked(slot: WebsiteImageSlot, event: Event): void {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';

    if (!file) {
        return;
    }

    cancel();
    editing.value = slot;
    confirmReset.value = null;
    const issue = fileProblem(file, props.images.maxBytes);

    if (issue) {
        problem.value =
            issue === 'type'
                ? tr(
                      'Only JPG, PNG or WebP pictures can be uploaded.',
                      'Можно загрузить только картинку JPG, PNG или WebP.',
                  )
                : tr(
                      `The file is too big: up to ${maxMb.value} MB.`,
                      `Файл слишком большой: можно до ${maxMb.value} МБ.`,
                  );

        return;
    }

    const url = URL.createObjectURL(file);
    const probe = new Image();
    probe.onload = () => {
        if (
            probe.naturalWidth < props.images.minSide ||
            probe.naturalHeight < props.images.minSide
        ) {
            URL.revokeObjectURL(url);
            problem.value = tr(
                `The picture is too small: at least ${props.images.minSide} pixels on each side.`,
                `Картинка слишком маленькая: нужно не меньше ${props.images.minSide} пикселей с каждой стороны.`,
            );

            return;
        }

        const focus = editing.value?.focus ?? [50, 50];
        chosen.value = {
            url,
            width: probe.naturalWidth,
            height: probe.naturalHeight,
        };
        upload.image = file;
        upload.focus_x = focus[0];
        upload.focus_y = focus[1];
    };
    probe.onerror = () => {
        URL.revokeObjectURL(url);
        problem.value = tr(
            'This picture could not be opened. Please save it again as JPG or PNG.',
            'Эту картинку не удалось открыть. Сохраните её заново как JPG или PNG.',
        );
    };
    probe.src = url;
}

function setFocus(event: MouseEvent): void {
    if (editing.value?.fit !== 'cover') {
        return;
    }

    const [x, y] = focusFromPoint(
        (event.currentTarget as HTMLElement).getBoundingClientRect(),
        event.clientX,
        event.clientY,
    );
    upload.focus_x = x;
    upload.focus_y = y;
}

function nudgeFocus(event: KeyboardEvent): void {
    const step = event.shiftKey ? 10 : 2;
    const moves: Record<string, [number, number]> = {
        ArrowLeft: [-step, 0],
        ArrowRight: [step, 0],
        ArrowUp: [0, -step],
        ArrowDown: [0, step],
    };
    const move = moves[event.key];

    if (!move || editing.value?.fit !== 'cover') {
        return;
    }

    event.preventDefault();
    upload.focus_x = Math.max(0, Math.min(100, upload.focus_x + move[0]));
    upload.focus_y = Math.max(0, Math.min(100, upload.focus_y + move[1]));
}

/** Frames that show what the computer and phone pictures will keep. */
const frames = computed(() => {
    const slot = editing.value;
    const image = chosen.value;

    if (!slot || !image || slot.fit !== 'cover') {
        return [];
    }

    return (['detail', 'card'] as const).flatMap((variant) => {
        const size = slot.variants[variant];

        if (!size || (variant === 'card' && !slot.phone)) {
            return [];
        }

        return [
            {
                variant,
                label:
                    variant === 'detail'
                        ? tr('Computer', 'Компьютер')
                        : tr('Phone', 'Телефон'),
                box: coverCrop(image, size, [upload.focus_x, upload.focus_y]),
            },
        ];
    });
});

const smallForDesktop = computed(() => {
    const size = editing.value?.variants.detail;

    return (
        !!size &&
        !!chosen.value &&
        chosen.value.width < size.width * 0.6 &&
        chosen.value.height < size.height * 0.6
    );
});

function send(): void {
    const slot = editing.value;

    if (!slot || !upload.image || upload.processing) {
        return;
    }

    upload.post(`/settings/website-design/images/${slot.key}`, {
        forceFormData: true,
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            cancel();
            editing.value = null;
            emit('changed');
        },
    });
}

function reset(slot: WebsiteImageSlot): void {
    if (confirmReset.value !== slot.key) {
        confirmReset.value = slot.key;

        return;
    }

    router.delete(`/settings/website-design/images/${slot.key}`, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => emit('changed'),
        onFinish: () => {
            confirmReset.value = null;
        },
    });
}

const uploadError = computed(
    () =>
        upload.errors.image ??
        (upload.errors as Record<string, string | undefined>).media ??
        upload.errors.focus_x ??
        upload.errors.focus_y,
);

// ---- footer picture of each page
const footerForm = useForm({ footer: { ...props.images.footer } });
const footerDirty = computed(
    () =>
        JSON.stringify(footerForm.footer) !==
        JSON.stringify(props.images.footer),
);
const footerThumb = computed(() => {
    const find = (key: string) =>
        props.images.slots.find((slot) => slot.key === key)?.variants.detail
            ?.url;

    return { road: find('footerRoad'), viewpoint: find('footerViewpoint') };
});

watch(
    () => props.images.footer,
    (footer) => {
        if (!footerForm.isDirty) {
            footerForm.defaults({ footer: { ...footer } });
            footerForm.reset();
        }
    },
);

function saveFooter(): void {
    footerForm.patch('/settings/website-design/footer-images', {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            footerForm.defaults({ footer: { ...props.images.footer } });
            footerForm.reset();
            emit('changed');
        },
    });
}

function formatDate(value: string | null): string {
    if (!value) {
        return '';
    }

    return new Date(value).toLocaleDateString(
        locale.value === 'ru' ? 'ru-RU' : 'en-GB',
        { day: 'numeric', month: 'short', year: 'numeric' },
    );
}

onUnmounted(releasePreview);
</script>

<template>
    <fieldset class="space-y-3" data-website-images>
        <legend class="text-sm font-semibold">
            {{ tr('Website images', 'Изображения сайта') }}
        </legend>
        <p class="text-xs text-muted-foreground">
            {{
                tr(
                    `Replace the design pictures with your own: JPG, PNG or WebP up to ${maxMb} MB. The website gets them at once, cut to the right size for computers and phones; “As designed” returns the original.`,
                    `Замените картинки дизайна своими: JPG, PNG или WebP до ${maxMb} МБ. Сайт получает их сразу, уже нарезанными под компьютер и телефон; «Как в дизайне» возвращает исходную.`,
                )
            }}
        </p>

        <div
            v-for="slot in images.slots"
            :key="slot.key"
            class="space-y-2 rounded-lg border p-3"
            :data-website-image-slot="slot.key"
        >
            <div class="flex items-start justify-between gap-2">
                <div>
                    <p class="text-sm font-medium">{{ slotLabel(slot.key) }}</p>
                    <p class="text-xs text-muted-foreground">
                        {{ tr(...(SLOT_HINTS[slot.key] ?? ['', ''])) }}
                    </p>
                </div>
                <span
                    class="shrink-0 rounded-full px-2 py-0.5 text-xs"
                    :class="
                        slot.custom
                            ? 'bg-orange-100 text-orange-900 dark:bg-orange-950 dark:text-orange-100'
                            : 'bg-muted text-muted-foreground'
                    "
                    >{{
                        slot.custom
                            ? `${tr('Yours', 'Своя')} · ${formatDate(slot.uploadedAt)}`
                            : tr('Default', 'Стандартная')
                    }}</span
                >
            </div>

            <div class="flex items-end gap-2">
                <figure class="min-w-0 flex-1 space-y-1">
                    <img
                        :src="slot.variants.detail?.url"
                        :alt="`${slotLabel(slot.key)} — ${tr('computer', 'компьютер')}`"
                        class="w-full rounded-md border object-cover"
                        :class="
                            slot.fit === 'contain'
                                ? 'bg-[repeating-conic-gradient(#d4d4d8_0_25%,#fafafa_0_50%)] bg-[length:16px_16px] object-contain dark:bg-[repeating-conic-gradient(#3f3f46_0_25%,#18181b_0_50%)]'
                                : ''
                        "
                        :style="{
                            aspectRatio: `${slot.variants.detail?.width} / ${slot.variants.detail?.height}`,
                        }"
                        loading="lazy"
                    />
                    <figcaption class="text-xs text-muted-foreground">
                        {{
                            slot.phone
                                ? tr('Computer', 'Компьютер')
                                : `${slot.variants.detail?.width}×${slot.variants.detail?.height}`
                        }}
                    </figcaption>
                </figure>
                <figure
                    v-if="slot.phone && slot.variants.card"
                    class="w-14 shrink-0 space-y-1"
                >
                    <img
                        :src="slot.variants.card.url"
                        :alt="`${slotLabel(slot.key)} — ${tr('phone', 'телефон')}`"
                        class="w-full rounded-md border object-cover"
                        :style="{
                            aspectRatio: `${slot.variants.card.width} / ${slot.variants.card.height}`,
                        }"
                        loading="lazy"
                    />
                    <figcaption class="text-xs text-muted-foreground">
                        {{ tr('Phone', 'Телефон') }}
                    </figcaption>
                </figure>
            </div>

            <div
                v-if="editing?.key === slot.key && (chosen || problem)"
                class="space-y-2 rounded-md bg-muted/50 p-2"
                data-website-image-editor
            >
                <template v-if="chosen">
                    <p v-if="slot.fit === 'cover'" class="text-xs">
                        {{
                            tr(
                                'Click the most important place in the picture: the frames show what computers and phones will see.',
                                'Нажмите на самое важное место картинки: рамки показывают, что увидят на компьютере и на телефоне.',
                            )
                        }}
                    </p>
                    <div
                        class="relative cursor-crosshair overflow-hidden rounded-md select-none"
                        :class="
                            slot.fit === 'contain'
                                ? 'cursor-default bg-[repeating-conic-gradient(#d4d4d8_0_25%,#fafafa_0_50%)] bg-[length:16px_16px]'
                                : ''
                        "
                        :role="slot.fit === 'cover' ? 'slider' : undefined"
                        :tabindex="slot.fit === 'cover' ? 0 : undefined"
                        :aria-label="
                            slot.fit === 'cover'
                                ? tr(
                                      'Focus point, arrow keys move it',
                                      'Главная точка, двигается стрелками',
                                  )
                                : undefined
                        "
                        :aria-valuetext="
                            slot.fit === 'cover'
                                ? `${upload.focus_x}% / ${upload.focus_y}%`
                                : undefined
                        "
                        @click="setFocus"
                        @keydown="nudgeFocus"
                    >
                        <img
                            :src="chosen.url"
                            alt=""
                            class="block w-full"
                            draggable="false"
                        />
                        <div
                            v-for="frame in frames"
                            :key="frame.variant"
                            class="pointer-events-none absolute border-2"
                            :class="
                                frame.variant === 'detail'
                                    ? 'border-orange-500'
                                    : 'border-dashed border-sky-400'
                            "
                            :style="{
                                left: `${frame.box.left}%`,
                                top: `${frame.box.top}%`,
                                width: `${frame.box.width}%`,
                                height: `${frame.box.height}%`,
                            }"
                        >
                            <span
                                class="absolute top-0 left-0 px-1 text-[10px] font-semibold text-white"
                                :class="
                                    frame.variant === 'detail'
                                        ? 'bg-orange-500'
                                        : 'bg-sky-500'
                                "
                                >{{ frame.label }}</span
                            >
                        </div>
                        <span
                            v-if="slot.fit === 'cover'"
                            class="pointer-events-none absolute size-4 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-white bg-orange-500 shadow"
                            :style="{
                                left: `${upload.focus_x}%`,
                                top: `${upload.focus_y}%`,
                            }"
                        />
                    </div>
                    <p
                        v-if="smallForDesktop"
                        class="text-xs text-amber-700 dark:text-amber-300"
                    >
                        {{
                            tr(
                                'This picture is quite small and may look blurry on big screens.',
                                'Картинка довольно маленькая и на больших экранах может выглядеть размытой.',
                            )
                        }}
                    </p>
                    <progress
                        v-if="upload.progress"
                        class="w-full accent-orange-500"
                        :value="upload.progress.percentage"
                        max="100"
                    />
                    <div class="grid grid-cols-2 gap-2">
                        <Button
                            type="button"
                            class="min-h-11"
                            :disabled="upload.processing"
                            data-website-image-send
                            @click="send"
                        >
                            <Upload aria-hidden="true" />
                            {{
                                upload.processing
                                    ? tr('Uploading…', 'Загрузка…')
                                    : tr('Upload', 'Загрузить')
                            }}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            class="min-h-11"
                            :disabled="upload.processing"
                            @click="
                                cancel();
                                editing = null;
                            "
                        >
                            <X aria-hidden="true" />
                            {{ tr('Cancel', 'Отмена') }}
                        </Button>
                    </div>
                </template>
                <p v-if="problem" class="text-sm text-red-600" role="alert">
                    {{ problem }}
                </p>
                <InputError :message="uploadError" />
            </div>

            <div class="grid grid-cols-2 gap-2">
                <label
                    class="inline-flex min-h-11 cursor-pointer items-center justify-center gap-2 rounded-md border bg-background px-3 text-sm font-medium shadow-xs transition-colors focus-within:ring-[3px] focus-within:ring-ring/50 hover:bg-accent hover:text-accent-foreground"
                    :class="
                        upload.processing
                            ? 'pointer-events-none opacity-50'
                            : ''
                    "
                >
                    <ImageUp class="size-4" aria-hidden="true" />
                    {{ tr('Replace', 'Заменить') }}
                    <input
                        type="file"
                        class="sr-only"
                        :accept="ACCEPTED_TYPES.join(',')"
                        :disabled="upload.processing"
                        :data-website-image-input="slot.key"
                        @change="picked(slot, $event)"
                    />
                </label>
                <Button
                    type="button"
                    variant="outline"
                    class="min-h-11"
                    :disabled="!slot.custom || !canDeleteRecords"
                    :title="
                        canDeleteRecords
                            ? undefined
                            : tr(
                                  'Only the owner can return the original picture.',
                                  'Вернуть исходную картинку может только владелец.',
                              )
                    "
                    @click="reset(slot)"
                >
                    <RotateCcw aria-hidden="true" />
                    {{
                        confirmReset === slot.key
                            ? tr('Sure? Click again', 'Точно? Ещё раз')
                            : tr('As designed', 'Как в дизайне')
                    }}
                </Button>
            </div>
        </div>

        <div class="space-y-2 rounded-lg border p-3" data-website-footer-images>
            <p class="text-sm font-medium">
                {{
                    tr(
                        'Footer picture on each page',
                        'Картинка подвала на каждой странице',
                    )
                }}
            </p>
            <div class="grid grid-cols-2 gap-2 text-xs text-muted-foreground">
                <figure class="space-y-1">
                    <img
                        :src="footerThumb.road"
                        alt=""
                        class="aspect-[2000/740] w-full rounded-md border object-cover"
                        loading="lazy"
                    />
                    <figcaption>{{ tr('Road', 'Дорога') }}</figcaption>
                </figure>
                <figure class="space-y-1">
                    <img
                        :src="footerThumb.viewpoint"
                        alt=""
                        class="aspect-[2000/740] w-full rounded-md border object-cover"
                        loading="lazy"
                    />
                    <figcaption>{{ tr('Viewpoint', 'Смотровая') }}</figcaption>
                </figure>
            </div>
            <div
                v-for="(label, page) in FOOTER_PAGE_LABELS"
                :key="page"
                class="grid grid-cols-[1fr_8.5rem] items-center gap-2"
            >
                <label :for="`website-footer-${page}`" class="text-sm">{{
                    tr(...label)
                }}</label>
                <select
                    :id="`website-footer-${page}`"
                    v-model="footerForm.footer[page]"
                    class="min-h-11 w-full rounded-md border bg-background px-2 text-sm"
                >
                    <option value="road">{{ tr('Road', 'Дорога') }}</option>
                    <option value="viewpoint">
                        {{ tr('Viewpoint', 'Смотровая') }}
                    </option>
                </select>
            </div>
            <InputError
                :message="
                    Object.values(
                        footerForm.errors as Record<string, string>,
                    )[0]
                "
            />
            <Button
                type="button"
                class="min-h-11 w-full"
                :disabled="!footerDirty || footerForm.processing"
                @click="saveFooter"
            >
                <Save aria-hidden="true" />
                {{ tr('Save footer pictures', 'Сохранить картинки подвала') }}
            </Button>
        </div>
    </fieldset>
</template>
