<script setup lang="ts">
import { Check } from '@lucide/vue';
import { onMounted, ref } from 'vue';
import { useLocale } from '@/composables/useLocale';
import type { AdminFonts } from '@/lib/adminFonts';
import {
    ADMIN_FONTS,
    readAdminFonts,
    storeAdminFonts,
    TIMELINE_FONTS,
} from '@/lib/adminFonts';

const { t } = useLocale();
const fonts = ref<AdminFonts>({ panel: 'default', timeline: 'default' });

onMounted(() => {
    fonts.value = readAdminFonts();
});

function choose(patch: Partial<AdminFonts>): void {
    fonts.value = { ...fonts.value, ...patch };
    storeAdminFonts(fonts.value);
}

const groups = [
    {
        key: 'panel',
        title: 'Panel text',
        hint: 'Menus, tables, forms and buttons.',
        options: ADMIN_FONTS,
        weight: 500,
        sample: 'Aa Бб 123',
    },
    {
        key: 'timeline',
        title: 'Timeline text',
        hint: 'Vehicle names and booking bars on the timeline.',
        options: TIMELINE_FONTS,
        weight: 700,
        sample: 'Honda · Иван',
    },
] as const;
</script>

<template>
    <div class="space-y-5">
        <div v-for="group in groups" :key="group.key" class="space-y-2">
            <div>
                <h4 class="text-sm font-medium">{{ t(group.title) }}</h4>
                <p class="text-xs text-muted-foreground">
                    {{ t(group.hint) }}
                </p>
            </div>
            <div class="grid grid-cols-2 gap-2 sm:grid-cols-3">
                <button
                    v-for="option in group.options"
                    :key="option.value"
                    type="button"
                    class="relative rounded-lg border px-3 py-2 text-left transition-colors hover:border-ring/60"
                    :class="
                        fonts[group.key] === option.value
                            ? 'border-ring ring-2 ring-ring/40'
                            : 'border-border'
                    "
                    :aria-pressed="fonts[group.key] === option.value"
                    :data-font-option="`${group.key}:${option.value}`"
                    @click="choose({ [group.key]: option.value })"
                >
                    <span
                        class="block truncate text-base"
                        :style="{
                            fontFamily: `'${option.family}', sans-serif`,
                            fontWeight: group.weight,
                        }"
                    >
                        {{ group.sample }}
                    </span>
                    <span class="mt-0.5 block text-xs text-muted-foreground">
                        {{ option.label }}
                        <template v-if="option.value === 'default'">
                            · {{ t('original') }}
                        </template>
                        <template v-if="'latinOnly' in option">
                            · {{ t('no Cyrillic') }}
                        </template>
                    </span>
                    <Check
                        v-if="fonts[group.key] === option.value"
                        class="absolute top-2 right-2 size-4"
                        aria-hidden="true"
                    />
                </button>
            </div>
        </div>
    </div>
</template>
