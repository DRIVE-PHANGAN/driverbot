<script setup lang="ts">
import { Check } from '@lucide/vue';
import { useAdminStyle } from '@/composables/useAdminStyle';
import { useLocale } from '@/composables/useLocale';
import type { AdminStyle } from '@/lib/adminStyles';

const { adminStyle, updateAdminStyle } = useAdminStyle();
const { t } = useLocale();

// Each preview is a tiny drawing of the panel: page, sidebar, card, accent.
type Option = {
    value: AdminStyle;
    label: string;
    hint: string;
    page: string;
    sidebar: string;
    card: string;
    line: string;
    accent: string;
    glow: string;
};

const options: Option[] = [
    {
        value: 'classic',
        label: 'Classic',
        hint: 'The original look, follows Light / Dark / System',
        page: '#0a0a0a',
        sidebar: '#121212',
        card: '#171717',
        line: '#262626',
        accent: '#fafafa',
        glow: 'transparent',
    },
    {
        value: 'midnight',
        label: 'Midnight blue',
        hint: 'Deep navy with indigo glow',
        page: '#070a1c',
        sidebar: '#0a0e24',
        card: '#0f1430',
        line: '#222a55',
        accent: '#6366f1',
        glow: 'rgba(99, 102, 241, 0.45)',
    },
    {
        value: 'silver',
        label: 'Silver grey',
        hint: 'Graphite and brushed silver, soft light',
        page: '#161a22',
        sidebar: '#1b2029',
        card: '#222833',
        line: '#363d4a',
        accent: '#d5dae3',
        glow: 'rgba(200, 210, 230, 0.35)',
    },
    {
        value: 'obsidian',
        label: 'Black style',
        hint: 'Pure black, hairlines, warm amber details',
        page: '#050505',
        sidebar: '#080808',
        card: '#0d0d0d',
        line: '#222222',
        accent: '#f5a65b',
        glow: 'rgba(245, 166, 91, 0.3)',
    },
    {
        value: 'fin-neon',
        label: 'Finance Blue',
        hint: 'Finance look: navy, neon blue and violet glass',
        page: '#070b1f',
        sidebar: '#060a1c',
        card: '#121a44',
        line: '#26306a',
        accent: '#3d5cff',
        glow: 'rgba(61, 92, 255, 0.55)',
    },
    {
        value: 'fin-graphite',
        label: 'Finance Black',
        hint: 'Finance look: hairline grid, sharp corners, no glow',
        page: '#0a0a0b',
        sidebar: '#0a0a0b',
        card: '#111113',
        line: '#2a2a2d',
        accent: '#f0a04b',
        glow: 'transparent',
    },
    {
        value: 'fin-silver',
        label: 'Finance Silver',
        hint: 'Finance look: blue-grey steel, light from the top',
        page: '#1b2030',
        sidebar: '#181c2a',
        card: '#2b3348',
        line: '#4e5873',
        accent: '#5b8cff',
        glow: 'rgba(91, 140, 255, 0.45)',
    },
];
</script>

<template>
    <div class="space-y-3">
        <div>
            <h3 class="text-sm font-medium">{{ t('Design style') }}</h3>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'Choose how the admin panel looks. Every style except Classic is always dark.',
                    )
                }}
            </p>
        </div>

        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <button
                v-for="option in options"
                :key="option.value"
                type="button"
                class="group relative overflow-hidden rounded-xl border p-2 text-left transition-all hover:border-ring/60"
                :class="
                    adminStyle === option.value
                        ? 'border-ring ring-2 ring-ring/40'
                        : 'border-border'
                "
                :aria-pressed="adminStyle === option.value"
                @click="updateAdminStyle(option.value)"
            >
                <!-- Mini panel preview -->
                <div
                    class="relative flex h-24 overflow-hidden rounded-lg"
                    :style="{
                        background: option.page,
                        boxShadow: `inset 0 0 0 1px ${option.line}`,
                    }"
                >
                    <div
                        class="pointer-events-none absolute -top-8 right-4 h-20 w-28 rounded-full blur-2xl"
                        :style="{ background: option.glow }"
                    />
                    <div
                        class="flex w-1/4 flex-col gap-1.5 p-2"
                        :style="{
                            background: option.sidebar,
                            borderRight: `1px solid ${option.line}`,
                        }"
                    >
                        <span
                            class="h-1.5 w-3/4 rounded-full"
                            :style="{ background: option.accent }"
                        />
                        <span
                            v-for="n in 4"
                            :key="n"
                            class="h-1 w-2/3 rounded-full opacity-40"
                            :style="{ background: option.accent }"
                        />
                    </div>
                    <div class="relative flex flex-1 flex-col gap-1.5 p-2">
                        <div class="flex gap-1.5">
                            <div
                                v-for="n in 3"
                                :key="n"
                                class="h-7 flex-1 rounded-md"
                                :style="{
                                    background: option.card,
                                    boxShadow: `inset 0 0 0 1px ${option.line}`,
                                }"
                            />
                        </div>
                        <div
                            class="relative flex-1 overflow-hidden rounded-md"
                            :style="{
                                background: option.card,
                                boxShadow: `inset 0 0 0 1px ${option.line}`,
                            }"
                        >
                            <svg
                                viewBox="0 0 100 30"
                                preserveAspectRatio="none"
                                class="absolute inset-0 h-full w-full"
                            >
                                <polyline
                                    points="0,24 12,20 24,22 36,14 48,16 60,9 72,12 84,6 100,4"
                                    fill="none"
                                    :stroke="option.accent"
                                    stroke-width="1.5"
                                    vector-effect="non-scaling-stroke"
                                />
                            </svg>
                        </div>
                    </div>
                </div>

                <div class="flex items-start justify-between gap-2 px-1 pt-2">
                    <div>
                        <div class="text-sm font-medium">
                            {{ t(option.label) }}
                        </div>
                        <div class="text-xs text-muted-foreground">
                            {{ t(option.hint) }}
                        </div>
                    </div>
                    <span
                        v-if="adminStyle === option.value"
                        class="mt-0.5 flex size-5 shrink-0 items-center justify-center rounded-full bg-primary text-primary-foreground"
                    >
                        <Check class="size-3.5" />
                    </span>
                </div>
            </button>
        </div>
    </div>
</template>
