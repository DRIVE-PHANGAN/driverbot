<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    Check,
    Copy,
    Monitor,
    MousePointerClick,
    RotateCcw,
    Save,
    Smartphone,
    Trash2,
} from '@lucide/vue';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import WebsiteImagesPanel from '@/components/website-design/WebsiteImagesPanel.vue';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';
import { useLocale } from '@/composables/useLocale';
import {
    BODY_FONTS,
    DEFAULT_THEME,
    DISPLAY_FONTS,
    FX_CHOICES,
    H1_RANGE,
    RANGES,
    normalizeTheme,
    PREVIEW_MESSAGE,
    RADIUS_RANGE,
    THEME_COLORS,
    themeCss,
} from '@/lib/websiteTheme';
import type { WebsiteImagesConfig } from '@/lib/websiteImages';
import type {
    FX_COLORS,
    WebsiteTheme,
    WebsiteThemeColor,
} from '@/lib/websiteTheme';

type Preset = { id: number; name: string; theme: WebsiteTheme };
type PreviewPage =
    'home' | 'terms' | 'contact' | 'scooters' | 'cars' | 'vehicle' | 'guide';

const props = defineProps<{
    theme: WebsiteTheme;
    revision: number;
    presets: Preset[];
    defaults: WebsiteTheme;
    builtInPresets: { name: string; theme: WebsiteTheme }[];
    previewPages: Partial<Record<PreviewPage, string>>;
    previewOrigin: string | null;
    designEnabled: boolean;
    hiddenPreviewUrl: string | null;
    hiddenPreviewHours: number;
    images: WebsiteImagesConfig;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Website design', href: '/settings/website-design' },
        ],
    },
});

const { locale } = useLocale();
const { canDeleteRecords } = useAdminCapabilities();
const tr = (english: string, russian: string) =>
    locale.value === 'ru' ? russian : english;

const colorLabels: Record<WebsiteThemeColor, [string, string]> = {
    bg: ['Page background', 'Фон страницы'],
    band: ['Section background', 'Фон выделенных блоков'],
    card: ['Cards', 'Карточки'],
    text: ['Headings and bold text', 'Заголовки и жирный текст'],
    soft: ['Main text', 'Основной текст'],
    muted: ['Secondary text', 'Второстепенный текст'],
    accent: ['Accent (orange)', 'Акцент (оранжевый)'],
    accentHi: ['Accent on hover', 'Акцент при наведении'],
    onAccent: ['Text on accent buttons', 'Текст на акцентных кнопках'],
};
const presetNames: Record<string, string> = {
    'Drive Phangan': 'Drive Phangan',
    Sunset: 'Закат',
    Ocean: 'Океан',
    Jungle: 'Джунгли',
    Light: 'Светлая',
    Minimal: 'Минимал',
};
const pageLabels: Record<PreviewPage, [string, string]> = {
    home: ['Home', 'Главная'],
    terms: ['Rental terms', 'Условия аренды'],
    contact: ['Contact', 'Контакты'],
    scooters: ['Scooters', 'Скутеры'],
    cars: ['Cars', 'Авто'],
    vehicle: ['Vehicle page', 'Страница транспорта'],
    guide: ['Island guide', 'Гид'],
};
const colorKeys = Object.keys(THEME_COLORS) as WebsiteThemeColor[];
const displayFonts = Object.keys(DISPLAY_FONTS);

const form = useForm({
    theme: normalizeTheme(props.theme),
    revision: props.revision,
});
const presetForm = useForm({ name: '', theme: normalizeTheme(props.theme) });
const saved = computed(() => normalizeTheme(props.theme));
const dirty = computed(
    () => JSON.stringify(form.theme) !== JSON.stringify(saved.value),
);
const notice = ref('');
const confirmDelete = ref<number | null>(null);

function apply(theme: WebsiteTheme): void {
    form.theme = normalizeTheme(theme);
    notice.value = '';
}

type FxColor = (typeof FX_COLORS)[number];
type FxSlider =
    | 'fxStroke'
    | 'fxBevel'
    | 'fxShadowStrength'
    | 'fxPlateOpacity'
    | 'fxSpacing';

const fxChoiceLabels: Record<string, [string, string]> = {
    h1: ['Main headings only', 'Только главные заголовки'],
    all: ['All large headings', 'Все крупные заголовки'],
    auto: ['As designed', 'Как в дизайне'],
    none: ['None', 'Нет'],
    soft: ['Soft', 'Мягкая'],
    hard: ['Hard', 'Жёсткая'],
    long: ['Long', 'Длинная'],
    glow: ['Glow', 'Свечение'],
    solid: ['Solid', 'Сплошная'],
    glass: ['Frosted glass', 'Матовое стекло'],
};

const fxRows = computed<
    {
        key: FxSlider;
        label: [string, string];
        unit: string;
        color?: FxColor;
        choice?: 'fxShadow' | 'fxPlate';
        off?: boolean;
    }[]
>(() => [
    {
        key: 'fxStroke',
        label: ['Outline', 'Обводка'],
        unit: 'px',
        color: 'fxStrokeColor',
    },
    {
        key: 'fxBevel',
        label: ['3D depth (bevel)', 'Объём (фаска)'],
        unit: 'px',
        color: 'fxBevelColor',
    },
    {
        key: 'fxShadowStrength',
        label: ['Shadow', 'Тень'],
        unit: '%',
        color: 'fxShadowColor',
        choice: 'fxShadow',
        off: ['auto', 'none'].includes(form.theme.fxShadow),
    },
    {
        key: 'fxPlateOpacity',
        label: ['Contrast plate', 'Подложка для контраста'],
        unit: '%',
        color: 'fxPlateColor',
        choice: 'fxPlate',
        off: form.theme.fxPlate === 'none',
    },
    {
        key: 'fxSpacing',
        label: ['Letter spacing', 'Расстояние между буквами'],
        unit: '',
    },
]);

type CardSlider =
    | 'cardStripOpacity'
    | 'cardStripBlur'
    | 'cardBoxOpacity'
    | 'cardChipOpacity'
    | 'cardImageSize'
    | 'cardImageHeight'
    | 'cardImageX'
    | 'cardTitleSize'
    | 'cardHoverStrength'
    | 'cardBevel'
    | 'panelShadow';

const cardBorderLabels: Record<string, [string, string]> = {
    auto: [
        'As designed (scooters: thin line, cars: accent)',
        'Как в дизайне (скутеры — тонкая линия, авто — акцент)',
    ],
    accent: ['Accent colour on all cards', 'Цвет акцента у всех карточек'],
    line: ['Thin line on all cards', 'Тонкая линия у всех карточек'],
    custom: ['My own colour', 'Свой цвет'],
    none: ['No frame', 'Без рамки'],
};

const cardRows: { key: CardSlider; label: [string, string]; unit: string }[] = [
    {
        key: 'cardStripOpacity',
        label: [
            'Price strip darkness (scooters; car features and price bar)',
            'Затемнение полосы с ценами (скутеры; у авто — полоса с удобствами и цены)',
        ],
        unit: '%',
    },
    {
        key: 'cardStripBlur',
        label: [
            'Price strip blur (frosted glass)',
            'Размытие под полосой цен (матовое стекло)',
        ],
        unit: 'px',
    },
    {
        key: 'cardBoxOpacity',
        label: [
            'Price boxes darkness (cars and scooters)',
            'Затемнение плашек с ценами (авто и скутеры)',
        ],
        unit: '%',
    },
    {
        key: 'cardChipOpacity',
        label: [
            'Spec chips glass (year, engine and other chips)',
            'Стекло плашек с характеристиками (год, двигатель и др.)',
        ],
        unit: '%',
    },
    {
        key: 'cardImageSize',
        label: [
            'Vehicle picture size (cars and scooters)',
            'Размер картинки транспорта (авто и скутеры)',
        ],
        unit: '%',
    },
    {
        key: 'cardImageX',
        label: [
            'Picture position: left (−) / right (+)',
            'Положение картинки: влево (−) / вправо (+)',
        ],
        unit: '%',
    },
    {
        key: 'cardImageHeight',
        label: ['Car picture height', 'Высота картинки у авто'],
        unit: '%',
    },
    {
        key: 'cardTitleSize',
        label: [
            'Card title size (cars and scooters)',
            'Размер названия на карточке (авто и скутеры)',
        ],
        unit: '%',
    },
    {
        key: 'cardHoverStrength',
        label: [
            'Hover effect strength (mouse on the card)',
            'Сила эффекта при наведении мыши на карточку',
        ],
        unit: '%',
    },
    {
        key: 'cardBevel',
        label: [
            'Bevel (3D edge) on cards and panels',
            'Объём (3D-край) у карточек и панелей',
        ],
        unit: 'px',
    },
    {
        key: 'panelShadow',
        label: [
            'Shadow under cards and panels (35 = as designed)',
            'Тень под карточками и панелями (35 — как в дизайне)',
        ],
        unit: '',
    },
];

function resetCards(): void {
    const theme = { ...form.theme };

    for (const key of Object.keys(DEFAULT_THEME) as (keyof WebsiteTheme)[]) {
        if (key.startsWith('card')) {
            (theme as Record<string, unknown>)[key] = DEFAULT_THEME[key];
        }
    }

    apply(theme);
}

// Page animations: an on/off switch each and, where it makes sense, a strength slider.
const animRows: {
    key: 'animReveal' | 'animTilt' | 'animHero' | 'animMobileBar';
    label: [string, string];
    hint: [string, string];
    strength?: 'animRevealStrength' | 'animTiltStrength' | 'animHeroStrength';
    strengthLabel?: [string, string];
    color?: 'animTiltColor';
    colorLabel?: [string, string];
}[] = [
    {
        key: 'animReveal',
        label: ['Reveal on scroll', 'Появление при прокрутке'],
        hint: [
            'Cards and sections fade in and slide up one after another, once, as they come into view.',
            'Карточки и разделы плавно выезжают снизу один за другим — один раз, когда попадают на экран.',
        ],
        strength: 'animRevealStrength',
        strengthLabel: ['Slide distance', 'Расстояние выезда'],
    },
    {
        key: 'animTilt',
        label: [
            '3D tilt and glow on vehicle cards',
            '3D-наклон и свечение карточек',
        ],
        hint: [
            'On a computer with a mouse the card leans towards the pointer and lights up. Phones keep the card still.',
            'На компьютере с мышью карточка наклоняется к курсору и подсвечивается. На телефоне карточка не двигается.',
        ],
        strength: 'animTiltStrength',
        strengthLabel: ['Tilt and glow strength', 'Сила наклона и свечения'],
        color: 'animTiltColor',
        colorLabel: ['Glow colour', 'Цвет свечения'],
    },
    {
        key: 'animHero',
        label: ['Living main picture', 'Живая главная картинка'],
        hint: [
            'Home page: the photo zooms in very slowly, the slogan appears word by word and the first button pulses softly.',
            'Главная страница: фото очень медленно приближается, слоган появляется по словам, первая кнопка мягко пульсирует.',
        ],
        strength: 'animHeroStrength',
        strengthLabel: ['Photo zoom', 'Приближение фото'],
    },
    {
        key: 'animMobileBar',
        label: ['Booking bar on phones', 'Нижняя панель на телефоне'],
        hint: [
            'A bar fixed at the bottom of the phone screen: Book · Telegram · WhatsApp (links from the contact settings).',
            'Панель внизу экрана телефона: Забронировать · Telegram · WhatsApp (ссылки из настроек контактов).',
        ],
    },
];
const animKeys = (Object.keys(DEFAULT_THEME) as (keyof WebsiteTheme)[]).filter(
    (key) => key.startsWith('anim'),
);

function resetAnimations(): void {
    const theme = { ...form.theme };

    for (const key of animKeys) {
        (theme as Record<string, unknown>)[key] = DEFAULT_THEME[key];
    }

    apply(theme);
}

function clearEffects(): void {
    const theme = { ...form.theme };

    for (const key of Object.keys(DEFAULT_THEME) as (keyof WebsiteTheme)[]) {
        if (key.startsWith('fx')) {
            (theme as Record<string, unknown>)[key] = DEFAULT_THEME[key];
        }
    }

    apply(theme);
}

function setColor(key: WebsiteThemeColor | FxColor, value: string): void {
    if (/^#[0-9a-fA-F]{6}$/.test(value)) {
        form.theme = { ...form.theme, [key]: value.toUpperCase() };
    }
}

function save(): void {
    if (form.processing) {
        return;
    }

    form.patch('/settings/website-design', {
        preserveScroll: true,
        onSuccess: () => {
            form.defaults({
                theme: normalizeTheme(props.theme),
                revision: props.revision,
            });
            form.reset();
            notice.value = tr(
                'Saved. Every visitor now sees this design.',
                'Сохранено. Все посетители сайта видят этот дизайн.',
            );
        },
    });
}

function reloadCurrent(): void {
    router.reload({
        only: ['theme', 'revision', 'presets'],
        onSuccess: () => {
            form.defaults({
                theme: normalizeTheme(props.theme),
                revision: props.revision,
            });
            form.resetAndClearErrors();
        },
    });
}

function savePreset(): void {
    presetForm.theme = { ...form.theme };
    presetForm.post('/settings/website-design/presets', {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            presetForm.reset('name');
            notice.value = tr('Preset saved.', 'Пресет сохранён.');
        },
    });
}

function deletePreset(preset: Preset): void {
    if (confirmDelete.value !== preset.id) {
        confirmDelete.value = preset.id;

        return;
    }

    router.delete(`/settings/website-design/presets/${preset.id}`, {
        preserveScroll: true,
        preserveState: true,
        onFinish: () => {
            confirmDelete.value = null;
        },
    });
}

async function copyCss(): Promise<void> {
    try {
        await navigator.clipboard.writeText(themeCss(form.theme));
        notice.value = tr('CSS copied.', 'CSS скопирован.');
    } catch {
        notice.value = tr(
            'Could not copy. Your browser blocked the clipboard.',
            'Не получилось скопировать: браузер не дал доступ к буферу обмена.',
        );
    }
}

// ---- live preview
const pageKeys = computed(
    () => Object.keys(props.previewPages) as PreviewPage[],
);
const previewPage = ref<PreviewPage>('home');
const previewWidth = ref<'desktop' | 'phone'>('desktop');
const frame = ref<HTMLIFrameElement>();
// Bumped after a picture changes, so the preview loads the page again with it.
const previewNonce = ref(0);
const previewUrl = computed(() => props.previewPages[previewPage.value]);

function sendTheme(): void {
    if (!props.previewOrigin) {
        return;
    }

    frame.value?.contentWindow?.postMessage(
        { type: PREVIEW_MESSAGE, theme: { ...form.theme } },
        props.previewOrigin,
    );
    frame.value?.contentWindow?.postMessage(
        { type: `${PREVIEW_MESSAGE}:pick`, on: picking.value },
        props.previewOrigin,
    );
}

// "Pick an element": a click in the preview opens the settings of that part of the page.
const picking = ref(false);
const picked = ref<string | null>(null);
const pickSettings: Record<string, { label: [string, string]; ids: string[] }> =
    {
        cardTitle: {
            label: ['Card title', 'Название на карточке'],
            ids: [
                'website-cardTitleSize',
                'website-card-title-fx',
                'website-font-display',
            ],
        },
        cardImage: {
            label: ['Vehicle picture', 'Картинка транспорта'],
            ids: [
                'website-cardImageSize',
                'website-cardImageX',
                'website-cardImageHeight',
            ],
        },
        cardBox: {
            label: ['Price box', 'Плашка с ценой'],
            ids: ['website-cardBoxOpacity'],
        },
        cardChip: {
            label: ['Spec chip', 'Плашка с характеристикой'],
            ids: ['website-cardChipOpacity'],
        },
        cardStrip: {
            label: ['Price strip', 'Полоса с ценами'],
            ids: ['website-cardStripOpacity', 'website-cardStripBlur'],
        },
        button: {
            label: ['Button', 'Кнопка'],
            ids: [
                'website-color-accent',
                'website-color-accentHi',
                'website-color-onAccent',
            ],
        },
        card: {
            label: ['Vehicle card', 'Карточка транспорта'],
            ids: [
                'website-card-border',
                'website-card-hover',
                'website-cardHoverStrength',
                'website-cardBevel',
                'website-panelShadow',
                'website-radius',
            ],
        },
        panel: {
            label: ['Panel', 'Панель'],
            ids: [
                'website-cardBevel',
                'website-panelShadow',
                'website-radius',
                'website-color-card',
            ],
        },
        header: {
            label: ['Top bar', 'Верхняя панель'],
            ids: ['website-headerOpacity', 'website-headerBlur'],
        },
        footer: {
            label: ['Footer', 'Подвал'],
            ids: ['website-footerSize'],
        },
        h1: {
            label: ['Main heading', 'Главный заголовок'],
            ids: ['website-h1', 'website-font-display', 'website-fx-scope'],
        },
        h2: {
            label: ['Section heading', 'Заголовок раздела'],
            ids: [
                'website-h2Ratio',
                'website-font-display',
                'website-fx-scope',
            ],
        },
        text: {
            label: ['Text', 'Текст'],
            ids: [
                'website-font-body',
                'website-color-text',
                'website-color-soft',
            ],
        },
    };

function togglePicking(): void {
    picking.value = !picking.value;
    picked.value = null;
    sendTheme();
}

function showPicked(target: string): void {
    const settings = pickSettings[target];

    if (!settings) {
        return;
    }

    picked.value = target;
    const boxes = settings.ids
        .map((id) => document.getElementById(id))
        .map(
            (element) =>
                element?.closest<HTMLElement>('.rounded-lg, .space-y-1') ??
                element,
        )
        .filter(
            (element): element is HTMLElement => element instanceof HTMLElement,
        );

    boxes[0]?.scrollIntoView({ behavior: 'smooth', block: 'center' });

    for (const box of boxes) {
        box.classList.add('ring-2', 'ring-orange-500', 'ring-offset-2');
        window.setTimeout(
            () =>
                box.classList.remove(
                    'ring-2',
                    'ring-orange-500',
                    'ring-offset-2',
                ),
            2500,
        );
    }
}

function onMessage(event: MessageEvent): void {
    const data = event.data as { type?: unknown; target?: unknown } | null;

    if (
        event.origin !== props.previewOrigin ||
        event.source !== frame.value?.contentWindow
    ) {
        return;
    }

    if (data?.type === `${PREVIEW_MESSAGE}:ready`) {
        sendTheme();
    } else if (
        data?.type === `${PREVIEW_MESSAGE}:picked` &&
        typeof data.target === 'string'
    ) {
        showPicked(data.target);
    }
}

function onBeforeUnload(event: BeforeUnloadEvent): void {
    if (dirty.value) {
        event.preventDefault();
        event.returnValue = '';
    }
}

watch(() => form.theme, sendTheme, { deep: true });
onMounted(() => {
    window.addEventListener('message', onMessage);
    window.addEventListener('beforeunload', onBeforeUnload);
});
onUnmounted(() => {
    window.removeEventListener('message', onMessage);
    window.removeEventListener('beforeunload', onBeforeUnload);
});

const swatch = (theme: WebsiteTheme) => [theme.bg, theme.card, theme.accent];
const chip =
    'flex min-h-11 items-center gap-2 rounded-lg border px-3 py-2 text-left text-sm font-medium transition-colors duration-[350ms] hover:bg-muted motion-reduce:transition-none';
</script>

<template>
    <Head :title="tr('Website design', 'Дизайн сайта')" />
    <div
        class="flex flex-col gap-6 p-4 lg:h-[calc(100dvh-5rem)] lg:flex-row lg:overflow-hidden"
        data-website-design
    >
        <section
            class="w-full shrink-0 space-y-6 lg:w-[360px] lg:overflow-y-auto lg:overscroll-contain lg:pr-3 xl:w-[380px]"
            :aria-label="tr('Design settings', 'Настройки дизайна')"
        >
            <div class="space-y-1">
                <h1 class="text-xl font-semibold">
                    {{ tr('Website design', 'Дизайн сайта') }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{
                        tr(
                            'Colours, fonts and sizes of the public website. Changes show in the preview at once; visitors see them after you save.',
                            'Цвета, шрифты и размеры публичного сайта. Изменения сразу видны в превью, посетители увидят их после сохранения.',
                        )
                    }}
                </p>
                <div
                    v-if="!designEnabled"
                    class="space-y-2 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100"
                    role="note"
                >
                    <p>
                        {{
                            tr(
                                'Visitors still see the classic website. The new design is visible only to you: in the preview below and through the button.',
                                'Посетители пока видят старый сайт. Новый дизайн видите только вы: в превью ниже и по кнопке.',
                            )
                        }}
                    </p>
                    <p v-if="hiddenPreviewUrl">
                        <a
                            :href="hiddenPreviewUrl"
                            target="_blank"
                            rel="noopener"
                            class="inline-flex items-center rounded-md bg-amber-600 px-3 py-1.5 font-medium text-white hover:bg-amber-700"
                        >
                            {{
                                tr(
                                    'Open the website in the new design (only you)',
                                    'Открыть сайт в новом дизайне (видно только вам)',
                                )
                            }}
                        </a>
                        <span class="ml-2 text-xs">
                            {{
                                tr(
                                    `Works in this browser for ${hiddenPreviewHours} hours.`,
                                    `Действует в этом браузере ${hiddenPreviewHours} часов.`,
                                )
                            }}
                        </span>
                    </p>
                    <p v-else>
                        {{
                            tr(
                                'The website is switched off on this server, so there is nothing to preview.',
                                'Сайт на этом сервере выключен, смотреть пока нечего.',
                            )
                        }}
                    </p>
                </div>
            </div>

            <fieldset class="space-y-3">
                <legend class="text-sm font-semibold">
                    {{ tr('Ready themes', 'Готовые темы') }}
                </legend>
                <div class="grid grid-cols-2 gap-2">
                    <button
                        v-for="preset in builtInPresets"
                        :key="preset.name"
                        type="button"
                        :class="chip"
                        @click="apply(preset.theme)"
                    >
                        <span class="flex shrink-0 overflow-hidden rounded">
                            <span
                                v-for="(color, index) in swatch(preset.theme)"
                                :key="index"
                                class="size-4"
                                :style="{ background: color }"
                            />
                        </span>
                        {{
                            locale === 'ru'
                                ? (presetNames[preset.name] ?? preset.name)
                                : preset.name
                        }}
                    </button>
                </div>
            </fieldset>

            <fieldset class="space-y-3">
                <legend class="text-sm font-semibold">
                    {{ tr('My presets', 'Мои пресеты') }}
                </legend>
                <p
                    v-if="presets.length === 0"
                    class="text-sm text-muted-foreground"
                >
                    {{
                        tr(
                            'None yet. Set up a design and save it under your own name.',
                            'Пока пусто. Настройте дизайн и сохраните его под своим названием.',
                        )
                    }}
                </p>
                <ul v-else class="space-y-2">
                    <li
                        v-for="preset in presets"
                        :key="preset.id"
                        class="flex items-center gap-2"
                    >
                        <button
                            type="button"
                            :class="[chip, 'min-w-0 flex-1']"
                            @click="apply(preset.theme)"
                        >
                            <span class="flex shrink-0 overflow-hidden rounded">
                                <span
                                    v-for="(color, index) in swatch(
                                        preset.theme,
                                    )"
                                    :key="index"
                                    class="size-4"
                                    :style="{ background: color }"
                                />
                            </span>
                            <span class="truncate">{{ preset.name }}</span>
                        </button>
                        <Button
                            v-if="canDeleteRecords"
                            type="button"
                            variant="outline"
                            class="min-h-11"
                            :aria-label="
                                tr(
                                    `Delete preset ${preset.name}`,
                                    `Удалить пресет ${preset.name}`,
                                )
                            "
                            @click="deletePreset(preset)"
                        >
                            <Trash2 aria-hidden="true" />
                            <span v-if="confirmDelete === preset.id">{{
                                tr('Delete?', 'Удалить?')
                            }}</span>
                        </Button>
                    </li>
                </ul>
                <form class="flex gap-2" @submit.prevent="savePreset">
                    <Label for="website-preset-name" class="sr-only">{{
                        tr('Preset name', 'Название пресета')
                    }}</Label>
                    <Input
                        id="website-preset-name"
                        v-model="presetForm.name"
                        maxlength="40"
                        required
                        class="min-h-11"
                        :placeholder="
                            tr(
                                'Name, e.g. New Year',
                                'Название, например «Новый год»',
                            )
                        "
                    />
                    <Button
                        type="submit"
                        variant="outline"
                        class="min-h-11"
                        :disabled="presetForm.processing"
                    >
                        {{ tr('Save preset', 'Сохранить') }}
                    </Button>
                </form>
                <InputError :message="presetForm.errors.name" />
            </fieldset>

            <fieldset class="space-y-2">
                <legend class="text-sm font-semibold">
                    {{ tr('Colours', 'Цвета') }}
                </legend>
                <div
                    v-for="key in colorKeys"
                    :key="key"
                    class="flex items-center justify-between gap-3"
                >
                    <Label :for="`website-color-${key}`" class="text-sm">{{
                        tr(...colorLabels[key])
                    }}</Label>
                    <span class="flex items-center gap-2">
                        <code class="text-xs text-muted-foreground">{{
                            form.theme[key]
                        }}</code>
                        <input
                            :id="`website-color-${key}`"
                            type="color"
                            class="h-11 w-14 cursor-pointer rounded-md border bg-transparent p-1"
                            :value="form.theme[key].toLowerCase()"
                            @input="
                                setColor(
                                    key,
                                    ($event.target as HTMLInputElement).value,
                                )
                            "
                        />
                    </span>
                </div>
                <InputError
                    v-for="key in colorKeys"
                    :key="`error-${key}`"
                    :message="form.errors[`theme.${key}` as never]"
                />
            </fieldset>

            <fieldset class="space-y-3">
                <legend class="text-sm font-semibold">
                    {{ tr('Fonts', 'Шрифты') }}
                </legend>
                <div class="space-y-1">
                    <Label for="website-font-display">{{
                        tr('Headings', 'Заголовки')
                    }}</Label>
                    <select
                        id="website-font-display"
                        v-model="form.theme.display"
                        class="min-h-11 w-full rounded-md border bg-background px-3 text-sm"
                    >
                        <option
                            v-for="font in displayFonts"
                            :key="font"
                            :value="font"
                        >
                            {{ font }}
                        </option>
                    </select>
                </div>
                <div class="space-y-1">
                    <Label for="website-font-body">{{
                        tr('Text', 'Основной текст')
                    }}</Label>
                    <select
                        id="website-font-body"
                        v-model="form.theme.body"
                        class="min-h-11 w-full rounded-md border bg-background px-3 text-sm"
                    >
                        <option
                            v-for="font in BODY_FONTS"
                            :key="font"
                            :value="font"
                        >
                            {{ font }}
                        </option>
                    </select>
                </div>
                <p class="text-xs text-muted-foreground">
                    {{
                        tr(
                            'Anton has no Cyrillic letters; Russian and Ukrainian headings then use a fallback font.',
                            'В Anton нет кириллицы: русские и украинские заголовки рисуются запасным шрифтом.',
                        )
                    }}
                </p>
            </fieldset>

            <fieldset class="space-y-3">
                <legend class="text-sm font-semibold">
                    {{ tr('Shape and size', 'Форма и размер') }}
                </legend>
                <div class="space-y-1">
                    <Label for="website-radius"
                        >{{ tr('Card corner radius', 'Скругление карточек') }}:
                        {{ form.theme.radius }}px</Label
                    >
                    <input
                        id="website-radius"
                        v-model.number="form.theme.radius"
                        type="range"
                        class="w-full accent-orange-500"
                        :min="RADIUS_RANGE[0]"
                        :max="RADIUS_RANGE[1]"
                        step="1"
                    />
                </div>
                <div class="space-y-1">
                    <Label for="website-h1"
                        >{{
                            tr(
                                'Main heading size',
                                'Размер главного заголовка',
                            )
                        }}: {{ form.theme.h1 }}px</Label
                    >
                    <input
                        id="website-h1"
                        v-model.number="form.theme.h1"
                        type="range"
                        class="w-full accent-orange-500"
                        :min="H1_RANGE[0]"
                        :max="H1_RANGE[1]"
                        step="2"
                    />
                </div>
                <div class="space-y-1">
                    <Label for="website-h2Ratio"
                        >{{
                            tr(
                                'Section heading size (share of the main heading)',
                                'Размер заголовков разделов (доля от главного)',
                            )
                        }}: {{ form.theme.h2Ratio }}%</Label
                    >
                    <input
                        id="website-h2Ratio"
                        v-model.number="form.theme.h2Ratio"
                        type="range"
                        class="w-full accent-orange-500"
                        :min="RANGES.h2Ratio[0]"
                        :max="RANGES.h2Ratio[1]"
                        step="1"
                    />
                </div>
                <div class="space-y-1">
                    <Label for="website-footerSize"
                        >{{
                            tr('Footer text size', 'Размер текста в подвале')
                        }}: {{ form.theme.footerSize }}%</Label
                    >
                    <input
                        id="website-footerSize"
                        v-model.number="form.theme.footerSize"
                        type="range"
                        class="w-full accent-orange-500"
                        :min="RANGES.footerSize[0]"
                        :max="RANGES.footerSize[1]"
                        step="5"
                    />
                </div>
                <div class="space-y-1">
                    <Label for="website-headerOpacity"
                        >{{
                            tr(
                                'Top bar background (0% = see-through, 100% = solid)',
                                'Фон верхней панели (0% — прозрачная, 100% — сплошная)',
                            )
                        }}: {{ form.theme.headerOpacity }}%</Label
                    >
                    <input
                        id="website-headerOpacity"
                        v-model.number="form.theme.headerOpacity"
                        type="range"
                        class="w-full accent-orange-500"
                        :min="RANGES.headerOpacity[0]"
                        :max="RANGES.headerOpacity[1]"
                        step="5"
                    />
                </div>
                <div class="space-y-1">
                    <Label for="website-headerBlur"
                        >{{
                            tr(
                                'Top bar blur (frosted glass)',
                                'Размытие под верхней панелью (матовое стекло)',
                            )
                        }}: {{ form.theme.headerBlur }}px</Label
                    >
                    <input
                        id="website-headerBlur"
                        v-model.number="form.theme.headerBlur"
                        type="range"
                        class="w-full accent-orange-500"
                        :min="RANGES.headerBlur[0]"
                        :max="RANGES.headerBlur[1]"
                        step="1"
                    />
                </div>
            </fieldset>

            <fieldset class="space-y-3" data-calendar-design>
                <legend class="text-sm font-semibold">
                    {{
                        tr(
                            'Calendar and booking block',
                            'Календарь и блок бронирования',
                        )
                    }}
                </legend>
                <p class="text-xs text-muted-foreground">
                    {{
                        tr(
                            'The availability calendar and the glass "Check price & availability" block on the vehicle page. Colours follow the accent colour above.',
                            'Календарь занятости и стеклянный блок «Цена и наличие» на странице транспорта. Цвета берутся из акцентного цвета выше.',
                        )
                    }}
                </p>
                <div class="space-y-1">
                    <Label for="website-calDayRadius"
                        >{{
                            tr(
                                'Day corner rounding (0 = square)',
                                'Скругление дней (0 — квадрат)',
                            )
                        }}: {{ form.theme.calDayRadius }}px</Label
                    >
                    <input
                        id="website-calDayRadius"
                        v-model.number="form.theme.calDayRadius"
                        type="range"
                        class="w-full accent-orange-500"
                        :min="RANGES.calDayRadius[0]"
                        :max="RANGES.calDayRadius[1]"
                        step="1"
                    />
                </div>
                <div class="space-y-1">
                    <Label for="website-calBusy">{{
                        tr('Booked days', 'Занятые дни')
                    }}</Label>
                    <select
                        id="website-calBusy"
                        v-model="form.theme.calBusy"
                        class="min-h-11 w-full rounded-md border bg-background px-3 text-sm"
                    >
                        <option value="hatch">
                            {{
                                tr(
                                    'Red striped ribbon',
                                    'Красная полосатая лента',
                                )
                            }}
                        </option>
                        <option value="solid">
                            {{
                                tr('Solid red ribbon', 'Сплошная красная лента')
                            }}
                        </option>
                        <option value="outline">
                            {{ tr('Outline only', 'Только контур') }}
                        </option>
                    </select>
                </div>
                <div class="space-y-1">
                    <Label for="website-glassRadius"
                        >{{ tr('Block corner rounding', 'Скругление блока') }}:
                        {{ form.theme.glassRadius }}px</Label
                    >
                    <input
                        id="website-glassRadius"
                        v-model.number="form.theme.glassRadius"
                        type="range"
                        class="w-full accent-orange-500"
                        :min="RANGES.glassRadius[0]"
                        :max="RANGES.glassRadius[1]"
                        step="1"
                    />
                </div>
                <div class="space-y-1">
                    <Label for="website-glassBlur"
                        >{{ tr('Glass blur', 'Размытие стекла') }}:
                        {{ form.theme.glassBlur }}px</Label
                    >
                    <input
                        id="website-glassBlur"
                        v-model.number="form.theme.glassBlur"
                        type="range"
                        class="w-full accent-orange-500"
                        :min="RANGES.glassBlur[0]"
                        :max="RANGES.glassBlur[1]"
                        step="1"
                    />
                </div>
                <div class="space-y-1">
                    <Label for="website-glassGlow"
                        >{{
                            tr(
                                'Orange edge and warm light',
                                'Оранжевая кромка и тёплый свет',
                            )
                        }}: {{ form.theme.glassGlow }}%</Label
                    >
                    <input
                        id="website-glassGlow"
                        v-model.number="form.theme.glassGlow"
                        type="range"
                        class="w-full accent-orange-500"
                        :min="RANGES.glassGlow[0]"
                        :max="RANGES.glassGlow[1]"
                        step="5"
                    />
                </div>
                <div class="space-y-1">
                    <Label for="website-numberGlow"
                        >{{ tr('Glowing numbers', 'Свечение цифр') }}:
                        {{ form.theme.numberGlow }}%</Label
                    >
                    <input
                        id="website-numberGlow"
                        v-model.number="form.theme.numberGlow"
                        type="range"
                        class="w-full accent-orange-500"
                        :min="RANGES.numberGlow[0]"
                        :max="RANGES.numberGlow[1]"
                        step="5"
                    />
                </div>
            </fieldset>

            <fieldset class="space-y-3" data-vehicle-cards>
                <legend class="text-sm font-semibold">
                    {{ tr('Vehicle cards', 'Карточки транспорта') }}
                </legend>
                <p class="text-xs text-muted-foreground">
                    {{
                        tr(
                            'How scooter and car cards look in the catalogue. Corner rounding is set above in "Shape and size".',
                            'Как выглядят карточки скутеров и авто в каталоге. Скругление углов настраивается выше, в «Форма и размер».',
                        )
                    }}
                </p>
                <Button
                    v-if="previewPages.scooters && previewPage !== 'scooters'"
                    type="button"
                    variant="outline"
                    class="min-h-11 w-full"
                    @click="previewPage = 'scooters'"
                >
                    {{
                        tr(
                            'Show scooters in the preview',
                            'Показать скутеры в превью',
                        )
                    }}
                </Button>
                <div class="space-y-1 rounded-lg border p-3">
                    <div class="flex items-center justify-between gap-2">
                        <Label for="website-card-border" class="text-sm">{{
                            tr('Card frame', 'Рамка карточки')
                        }}</Label>
                        <input
                            v-if="form.theme.cardBorder === 'custom'"
                            type="color"
                            class="h-11 w-14 cursor-pointer rounded-md border bg-transparent p-1"
                            :aria-label="
                                tr('Card frame colour', 'Цвет рамки карточки')
                            "
                            :value="form.theme.cardBorderColor.toLowerCase()"
                            @input="
                                setColor(
                                    'cardBorderColor',
                                    ($event.target as HTMLInputElement).value,
                                )
                            "
                        />
                    </div>
                    <select
                        id="website-card-border"
                        v-model="form.theme.cardBorder"
                        class="min-h-11 w-full rounded-md border bg-background px-3 text-sm"
                    >
                        <option
                            v-for="choice in FX_CHOICES.cardBorder"
                            :key="choice"
                            :value="choice"
                        >
                            {{ tr(...cardBorderLabels[choice]) }}
                        </option>
                    </select>
                </div>
                <div class="space-y-1 rounded-lg border p-3">
                    <Label for="website-card-title-fx" class="text-sm">{{
                        tr(
                            'Effects on card titles',
                            'Эффекты на названиях карточек',
                        )
                    }}</Label>
                    <select
                        id="website-card-title-fx"
                        v-model="form.theme.cardTitleFx"
                        class="min-h-11 w-full rounded-md border bg-background px-3 text-sm"
                    >
                        <option value="off">
                            {{ tr('Off', 'Выключены') }}
                        </option>
                        <option value="on">
                            {{
                                tr(
                                    'Same stroke, shadow, bevel and spacing as headings',
                                    'Та же обводка, тень, объём и разрядка, что у заголовков',
                                )
                            }}
                        </option>
                    </select>
                    <p class="text-xs text-muted-foreground">
                        {{
                            tr(
                                'The effects themselves are set below in "Heading effects".',
                                'Сами эффекты настраиваются ниже, в «Эффекты заголовков».',
                            )
                        }}
                    </p>
                </div>
                <div class="space-y-1 rounded-lg border p-3">
                    <Label for="website-card-hover" class="text-sm">{{
                        tr('Hover effect', 'Эффект при наведении')
                    }}</Label>
                    <select
                        id="website-card-hover"
                        v-model="form.theme.cardHover"
                        class="min-h-11 w-full rounded-md border bg-background px-3 text-sm"
                    >
                        <option value="none">{{ tr('None', 'Нет') }}</option>
                        <option value="bright">
                            {{
                                tr(
                                    'Brighter, more contrast picture',
                                    'Картинка ярче и контрастнее',
                                )
                            }}
                        </option>
                        <option value="shine">
                            {{
                                tr(
                                    'Brighter picture and a light sweep',
                                    'Ярче и пробегающий блик',
                                )
                            }}
                        </option>
                    </select>
                </div>
                <div
                    v-for="row in cardRows"
                    :key="row.key"
                    class="space-y-1 rounded-lg border p-3"
                >
                    <Label :for="`website-${row.key}`" class="text-sm"
                        >{{ tr(...row.label) }}: {{ form.theme[row.key]
                        }}{{ row.unit }}</Label
                    >
                    <input
                        :id="`website-${row.key}`"
                        v-model.number="form.theme[row.key]"
                        type="range"
                        class="w-full accent-orange-500"
                        :min="RANGES[row.key][0]"
                        :max="RANGES[row.key][1]"
                        step="1"
                    />
                </div>
                <InputError
                    v-for="key in [
                        'cardBorder',
                        'cardBorderColor',
                        'cardTitleFx',
                        'cardHover',
                        ...cardRows.map((row) => row.key),
                    ]"
                    :key="`error-${key}`"
                    :message="form.errors[`theme.${key}` as never]"
                />
                <Button
                    type="button"
                    variant="outline"
                    class="min-h-11 w-full"
                    @click="resetCards"
                >
                    {{ tr('Cards as designed', 'Карточки как в дизайне') }}
                </Button>
            </fieldset>

            <fieldset class="space-y-3" data-heading-effects>
                <legend class="text-sm font-semibold">
                    {{ tr('Heading effects', 'Эффекты заголовков') }}
                </legend>
                <div class="space-y-1">
                    <Label for="website-fx-scope">{{
                        tr('Apply to', 'Применять к')
                    }}</Label>
                    <select
                        id="website-fx-scope"
                        v-model="form.theme.fxScope"
                        class="min-h-11 w-full rounded-md border bg-background px-3 text-sm"
                    >
                        <option
                            v-for="choice in FX_CHOICES.fxScope"
                            :key="choice"
                            :value="choice"
                        >
                            {{ tr(...fxChoiceLabels[choice]) }}
                        </option>
                    </select>
                </div>
                <div
                    v-for="row in fxRows"
                    :key="row.key"
                    class="space-y-1 rounded-lg border p-3"
                >
                    <div class="flex items-center justify-between gap-2">
                        <Label :for="`website-${row.key}`" class="text-sm"
                            >{{ tr(...row.label) }}: {{ form.theme[row.key]
                            }}{{ row.unit }}</Label
                        >
                        <input
                            v-if="row.color"
                            type="color"
                            class="h-11 w-14 cursor-pointer rounded-md border bg-transparent p-1"
                            :aria-label="
                                tr(
                                    `${row.label[0]} colour`,
                                    `Цвет: ${row.label[1]}`,
                                )
                            "
                            :value="form.theme[row.color].toLowerCase()"
                            @input="
                                setColor(
                                    row.color,
                                    ($event.target as HTMLInputElement).value,
                                )
                            "
                        />
                    </div>
                    <select
                        v-if="row.choice"
                        v-model="form.theme[row.choice]"
                        class="min-h-11 w-full rounded-md border bg-background px-3 text-sm"
                        :aria-label="tr(...row.label)"
                    >
                        <option
                            v-for="choice in FX_CHOICES[row.choice]"
                            :key="choice"
                            :value="choice"
                        >
                            {{ tr(...fxChoiceLabels[choice]) }}
                        </option>
                    </select>
                    <input
                        :id="`website-${row.key}`"
                        v-model.number="form.theme[row.key]"
                        type="range"
                        class="w-full accent-orange-500 disabled:opacity-40"
                        :min="RANGES[row.key][0]"
                        :max="RANGES[row.key][1]"
                        :disabled="row.off"
                        step="1"
                    />
                </div>
                <Button
                    type="button"
                    variant="outline"
                    class="min-h-11 w-full"
                    @click="clearEffects"
                >
                    {{ tr('Remove all effects', 'Убрать все эффекты') }}
                </Button>
            </fieldset>

            <fieldset class="space-y-3" data-animations>
                <legend class="text-sm font-semibold">
                    {{ tr('Animations', 'Анимации') }}
                </legend>
                <p class="text-xs text-muted-foreground">
                    {{
                        tr(
                            'Visitors who switched off animations in their phone or computer settings see no movement.',
                            'Посетители, которые выключили анимации в настройках телефона или компьютера, движения не увидят.',
                        )
                    }}
                </p>
                <div
                    v-for="row in animRows"
                    :key="row.key"
                    class="space-y-2 rounded-lg border p-3"
                >
                    <div class="flex items-center justify-between gap-2">
                        <label
                            :for="`website-${row.key}`"
                            class="flex min-h-11 flex-1 cursor-pointer items-center gap-3 text-sm font-medium"
                        >
                            <input
                                :id="`website-${row.key}`"
                                type="checkbox"
                                class="size-5 shrink-0 accent-orange-500"
                                :checked="form.theme[row.key] === 'on'"
                                @change="
                                    form.theme[row.key] = (
                                        $event.target as HTMLInputElement
                                    ).checked
                                        ? 'on'
                                        : 'off'
                                "
                            />
                            {{ tr(...row.label) }}
                        </label>
                        <input
                            v-if="row.color"
                            type="color"
                            class="h-11 w-14 cursor-pointer rounded-md border bg-transparent p-1"
                            :aria-label="tr(...row.colorLabel!)"
                            :value="form.theme[row.color].toLowerCase()"
                            @input="
                                setColor(
                                    row.color,
                                    ($event.target as HTMLInputElement).value,
                                )
                            "
                        />
                    </div>
                    <p class="text-xs text-muted-foreground">
                        {{ tr(...row.hint) }}
                    </p>
                    <template v-if="row.strength">
                        <Label :for="`website-${row.strength}`" class="text-sm"
                            >{{ tr(...row.strengthLabel!) }}:
                            {{ form.theme[row.strength] }}%</Label
                        >
                        <input
                            :id="`website-${row.strength}`"
                            v-model.number="form.theme[row.strength]"
                            type="range"
                            class="w-full accent-orange-500 disabled:opacity-40"
                            :min="RANGES[row.strength][0]"
                            :max="RANGES[row.strength][1]"
                            :disabled="form.theme[row.key] !== 'on'"
                            step="1"
                        />
                    </template>
                </div>
                <InputError
                    v-for="key in animKeys"
                    :key="`error-${key}`"
                    :message="form.errors[`theme.${key}` as never]"
                />
                <Button
                    type="button"
                    variant="outline"
                    class="min-h-11 w-full"
                    @click="resetAnimations"
                >
                    {{ tr('Animations as designed', 'Анимации как в дизайне') }}
                </Button>
            </fieldset>

            <WebsiteImagesPanel :images="images" @changed="previewNonce++" />

            <div class="sticky bottom-0 space-y-2 border-t bg-background py-3">
                <Button
                    type="button"
                    class="min-h-11 w-full"
                    :disabled="form.processing || !dirty"
                    @click="save"
                >
                    <Save aria-hidden="true" />
                    {{ tr('Save for all visitors', 'Сохранить для всех') }}
                </Button>
                <div class="grid grid-cols-3 gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        class="min-h-11"
                        :disabled="!dirty"
                        @click="apply(saved)"
                    >
                        <RotateCcw aria-hidden="true" />
                        {{ tr('Undo', 'Отменить') }}
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        class="min-h-11"
                        @click="apply(defaults)"
                    >
                        <Check aria-hidden="true" />
                        {{ tr('Default', 'По умолч.') }}
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        class="min-h-11"
                        @click="copyCss"
                    >
                        <Copy aria-hidden="true" />
                        CSS
                    </Button>
                </div>
                <p
                    v-if="dirty"
                    class="text-sm text-amber-700 dark:text-amber-300"
                >
                    {{
                        tr(
                            'Unsaved changes: only you see them in the preview.',
                            'Есть несохранённые изменения: их видите только вы в превью.',
                        )
                    }}
                </p>
                <p class="text-sm" role="status" aria-live="polite">
                    {{ notice }}
                </p>
                <div
                    v-if="form.errors.revision"
                    class="space-y-2 text-sm text-red-600"
                >
                    <p>
                        {{
                            tr(
                                'The design was changed in another window. Load the current version before saving.',
                                'Дизайн изменили в другом окне. Загрузите текущую версию перед сохранением.',
                            )
                        }}
                    </p>
                    <Button
                        type="button"
                        variant="outline"
                        @click="reloadCurrent"
                        >{{
                            tr('Load current design', 'Загрузить текущий')
                        }}</Button
                    >
                </div>
            </div>
        </section>

        <section
            class="flex min-w-0 flex-1 flex-col gap-3"
            :aria-label="tr('Live preview', 'Живое превью')"
        >
            <div
                v-if="pageKeys.length > 0"
                class="flex flex-wrap items-center gap-2"
            >
                <div
                    class="flex flex-wrap gap-1"
                    role="group"
                    :aria-label="tr('Preview page', 'Страница превью')"
                >
                    <Button
                        v-for="key in pageKeys"
                        :key="key"
                        type="button"
                        size="sm"
                        :variant="previewPage === key ? 'default' : 'outline'"
                        class="min-h-11"
                        :aria-pressed="previewPage === key"
                        @click="previewPage = key"
                        >{{ tr(...pageLabels[key]) }}</Button
                    >
                </div>
                <div
                    class="ml-auto flex gap-1"
                    role="group"
                    :aria-label="tr('Screen', 'Экран')"
                >
                    <Button
                        v-if="previewOrigin"
                        type="button"
                        size="sm"
                        class="min-h-11"
                        :variant="picking ? 'default' : 'outline'"
                        :aria-pressed="picking"
                        data-preview-pick
                        @click="togglePicking"
                        ><MousePointerClick aria-hidden="true" />{{
                            tr('Pick an element', 'Выбрать элемент')
                        }}</Button
                    >
                    <Button
                        type="button"
                        size="sm"
                        class="min-h-11"
                        :variant="
                            previewWidth === 'desktop' ? 'default' : 'outline'
                        "
                        :aria-pressed="previewWidth === 'desktop'"
                        :aria-label="tr('Computer', 'Компьютер')"
                        @click="previewWidth = 'desktop'"
                        ><Monitor aria-hidden="true"
                    /></Button>
                    <Button
                        type="button"
                        size="sm"
                        class="min-h-11"
                        :variant="
                            previewWidth === 'phone' ? 'default' : 'outline'
                        "
                        :aria-pressed="previewWidth === 'phone'"
                        :aria-label="tr('Phone', 'Телефон')"
                        @click="previewWidth = 'phone'"
                        ><Smartphone aria-hidden="true"
                    /></Button>
                </div>
            </div>
            <p
                v-if="picking"
                class="rounded-lg border border-orange-300 bg-orange-50 px-3 py-2 text-sm text-orange-900 dark:border-orange-700 dark:bg-orange-950 dark:text-orange-100"
                role="status"
            >
                {{
                    picked
                        ? `${tr('Selected', 'Выбрано')}: ${tr(...pickSettings[picked].label)} — ${tr('its settings are highlighted on the left.', 'его настройки подсвечены слева.')}`
                        : tr(
                              'Click any part of the preview to open its settings. Links do not open while this is on.',
                              'Нажмите на любую часть превью — откроются её настройки. Пока режим включён, ссылки не открываются.',
                          )
                }}
            </p>
            <div
                v-if="previewUrl"
                class="flex min-h-0 flex-1 justify-center overflow-hidden rounded-lg border bg-muted"
            >
                <iframe
                    ref="frame"
                    :key="`${previewUrl}#${previewNonce}`"
                    :src="previewUrl"
                    :title="tr('Website preview', 'Превью сайта')"
                    class="h-[78vh] bg-white transition-[width] duration-[350ms] motion-reduce:transition-none lg:h-full"
                    :class="previewWidth === 'phone' ? 'w-[390px]' : 'w-full'"
                    @load="sendTheme"
                />
            </div>
            <p
                v-else
                class="rounded-lg border p-4 text-sm text-muted-foreground"
            >
                {{
                    tr(
                        'The public website is switched off on this server, so there is nothing to preview.',
                        'Публичный сайт на этом сервере выключен, показывать в превью нечего.',
                    )
                }}
            </p>
        </section>
    </div>
</template>
