<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';
import AdminFontPicker from '@/components/AdminFontPicker.vue';
import AdminStylePicker from '@/components/AdminStylePicker.vue';
import AppearanceTabs from '@/components/AppearanceTabs.vue';
import Heading from '@/components/Heading.vue';
import TimelineColorsEditor from '@/components/TimelineColorsEditor.vue';
import TimelinePreview from '@/components/TimelinePreview.vue';
import { useAdminStyle } from '@/composables/useAdminStyle';
import { useLocale } from '@/composables/useLocale';
import type { AdminStyle } from '@/lib/adminStyles';
import { edit } from '@/routes/appearance';
import type { TimelineOccupancyStatus } from '@/types';

type Palette = Record<TimelineOccupancyStatus, string>;
type DarkStyle = Exclude<AdminStyle, 'classic'>;

// "Design & colors": light / dark, design style and fonts are personal;
// timeline palettes are shared and only sent to administrators who manage.
const props = defineProps<{
    timeline_palettes: Record<AdminStyle, Palette>;
    timeline_colors?: {
        colors: Palette;
        defaults: Palette;
        revision: number;
        themes: Record<DarkStyle, Palette>;
        theme_defaults: Record<DarkStyle, Palette>;
    };
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Design & colors',
                href: edit(),
            },
        ],
    },
});

const { t } = useLocale();
const { adminStyle } = useAdminStyle();

const paletteTabs: { value: AdminStyle; label: string }[] = [
    { value: 'classic', label: 'Classic' },
    { value: 'midnight', label: 'Midnight blue' },
    { value: 'silver', label: 'Silver grey' },
    { value: 'obsidian', label: 'Black style' },
    { value: 'fin-neon', label: 'Finance Blue' },
    { value: 'fin-graphite', label: 'Finance Black' },
    { value: 'fin-silver', label: 'Finance Silver' },
];
const paletteTab = ref<AdminStyle>('classic');

// Open the palette of the style in use.
onMounted(() => {
    paletteTab.value = adminStyle.value;
});

// Choosing a design style opens its palette, so the preview shows that style.
watch(adminStyle, (style) => {
    paletteTab.value = style;
});

// Unsaved colours from the editor; saved palettes otherwise.
const editedColors = ref<Palette | null>(null);
const previewColors = computed(
    () => editedColors.value ?? props.timeline_palettes[paletteTab.value],
);
const previewLabel = computed(
    () =>
        paletteTabs.find((tab) => tab.value === paletteTab.value)?.label ??
        'Classic',
);
watch(paletteTab, () => {
    editedColors.value = null;
});

const palette = computed(() => {
    const config = props.timeline_colors;

    if (!config) {
        return null;
    }

    if (paletteTab.value === 'classic') {
        return {
            colors: config.colors,
            defaults: config.defaults,
            theme: null,
        };
    }

    return {
        colors: config.themes[paletteTab.value],
        defaults: config.theme_defaults[paletteTab.value],
        theme: paletteTab.value,
    };
});
</script>

<template>
    <Head :title="t('Design & colors')" />

    <h1 class="sr-only">{{ t('Design & colors') }}</h1>

    <div
        class="grid gap-10 xl:grid-cols-[minmax(0,36rem)_minmax(0,1fr)] xl:items-start"
    >
        <aside class="xl:sticky xl:top-6 xl:order-2">
            <TimelinePreview
                :colors="previewColors"
                :design-style="adminStyle"
                :palette-label="previewLabel"
            />
        </aside>

        <div class="min-w-0 space-y-10 xl:order-1">
            <section class="space-y-6">
                <Heading
                    variant="small"
                    title="Design & colors"
                    description="The look of the admin panel for your account: theme, style and fonts."
                />
                <AppearanceTabs />
                <AdminStylePicker />
            </section>

            <section class="space-y-4" aria-labelledby="fonts-heading">
                <div>
                    <h3 id="fonts-heading" class="text-sm font-medium">
                        {{ t('Fonts') }}
                    </h3>
                    <p class="text-sm text-muted-foreground">
                        {{ t('Saved in this browser, for your account only.') }}
                    </p>
                </div>
                <AdminFontPicker />
            </section>

            <section
                v-if="timeline_colors && palette"
                id="timeline-colors"
                class="scroll-mt-6 space-y-4"
                aria-labelledby="timeline-colors-heading"
            >
                <div>
                    <h3
                        id="timeline-colors-heading"
                        class="text-sm font-medium"
                    >
                        {{ t('Timeline colors') }}
                    </h3>
                    <p class="text-sm text-muted-foreground">
                        {{
                            t(
                                'Each style has its own status colors. They are shared with everyone who uses the timeline in that style.',
                            )
                        }}
                    </p>
                </div>

                <div
                    class="inline-flex flex-wrap gap-1 rounded-lg bg-neutral-100 p-1 dark:bg-neutral-800"
                    role="tablist"
                    :aria-label="t('Timeline colors')"
                >
                    <button
                        v-for="tab in paletteTabs"
                        :key="tab.value"
                        type="button"
                        role="tab"
                        :aria-selected="paletteTab === tab.value"
                        class="rounded-md px-3.5 py-1.5 text-sm transition-colors"
                        :class="
                            paletteTab === tab.value
                                ? 'bg-white shadow-xs dark:bg-neutral-700 dark:text-neutral-100'
                                : 'text-neutral-500 hover:bg-neutral-200/60 hover:text-black dark:text-neutral-400 dark:hover:bg-neutral-700/60'
                        "
                        @click="paletteTab = tab.value"
                    >
                        {{ t(tab.label) }}
                        <span
                            v-if="adminStyle === tab.value"
                            class="ml-1 text-xs opacity-70"
                            >· {{ t('in use') }}</span
                        >
                    </button>
                </div>

                <TimelineColorsEditor
                    :key="palette.theme ?? 'classic'"
                    :colors="palette.colors"
                    :defaults="palette.defaults"
                    :revision="timeline_colors.revision"
                    :theme="palette.theme"
                    @preview="editedColors = $event"
                />
            </section>
        </div>
    </div>
</template>
