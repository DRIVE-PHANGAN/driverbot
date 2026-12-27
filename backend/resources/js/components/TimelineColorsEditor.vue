<script setup lang="ts">
import { Link, router, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Check, ChevronDown, RotateCcw, Save } from '@lucide/vue';
import {
    PopoverClose,
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
} from 'reka-ui';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useLocale } from '@/composables/useLocale';
import {
    isTimelineColor,
    timelineColorStyle,
    timelineStatusClasses,
    timelineStatusLabels,
} from '@/lib/timeline';
import type { TimelineOccupancyStatus } from '@/types';

type Colors = Record<TimelineOccupancyStatus, string>;

// Editor of one timeline palette: the classic one (theme null) or the palette
// of a dark admin design style. All palettes share one revision counter.
const props = defineProps<{
    colors: Colors;
    defaults: Colors;
    revision: number;
    theme: string | null;
}>();

const { t } = useLocale();

// Design style palettes have no CSS class fallback: always paint inline.
function previewStyle(status: TimelineOccupancyStatus) {
    const color = form.colors[status];
    const style =
        props.theme !== null || color.toUpperCase() !== props.defaults[status]
            ? timelineColorStyle(color)
            : undefined;

    return isTimelineColor(color) ? { ...style, '--admin-glow': color } : style;
}
const statuses = Object.keys(props.defaults) as TimelineOccupancyStatus[];
// 80 swatches, 8 rows of 10, from the owner's palette reference.
// prettier-ignore
const swatches = [
    '#FCEE8A', '#F9D85E', '#F8C394', '#F4918A', '#F5B7C9', '#F8CAE8', '#F2B6F8', '#DFC3FB', '#C4B9FC', '#B9B6FD',
    '#3E64FB', '#4B8AF8', '#72BDFB', '#8AE7FB', '#7CEBF2', '#90F2E8', '#92F1D3', '#98EFB6', '#A9F3A4', '#D4FB98',
    '#369A5D', '#48CC63', '#79D95E', '#BEEF5A', '#C6F36B', '#E7F99A', '#FAF7A9', '#FBEFC1', '#F9D59E', '#F6C6A1',
    '#F7A51E', '#F68B3A', '#F27E5C', '#F27A72', '#F06F7E', '#EC6993', '#EC56AA', '#E05BC2', '#B95AD9', '#A24FF8',
    '#7C4DFB', '#8656F8', '#A07AF4', '#9290FA', '#6E93EE', '#86C3FC', '#A3D2FD', '#B6D9FD', '#C7DBFD', '#DDE8FC',
    '#FFFFFF', '#FAF7F0', '#F9F1E1', '#F2E8D6', '#DDD5C6', '#C2B8AA', '#AAAAAA', '#9BA3AB', '#78869C', '#445267',
    '#1E2942', '#1F566C', '#2D8790', '#4BB0A0', '#7FC8A1', '#91AA88', '#869163', '#7C7E47', '#827550', '#7C6144',
    '#15191F', '#343E4D', '#313B57', '#67638A', '#6C3F6C', '#762440', '#EC5A5F', '#F2873E', '#F7B92C', '#FBED07',
];
const form = useForm({
    colors: { ...props.colors },
    revision: props.revision,
    theme: props.theme,
});
const reloading = ref(false);

const emit = defineEmits<{ preview: [colors: Colors] }>();

// Live colours for the timeline preview: unsaved edits, while a hex code
// being typed is incomplete the saved colour stays.
watch(
    () => ({ ...form.colors }),
    (colors) =>
        emit(
            'preview',
            Object.fromEntries(
                statuses.map((status) => [
                    status,
                    isTimelineColor(colors[status])
                        ? colors[status]
                        : props.colors[status],
                ]),
            ) as Colors,
        ),
    { immediate: true },
);
const validColors = computed(() =>
    statuses.every((status) => isTimelineColor(form.colors[status])),
);

function colorError(status: TimelineOccupancyStatus): string | undefined {
    if (!isTimelineColor(form.colors[status])) {
        return t('Use six hexadecimal digits after #.');
    }

    const error = form.errors[`colors.${status}`];

    return error ? t(error) : undefined;
}

function syncSavedColors(): void {
    form.defaults({
        colors: { ...props.colors },
        revision: props.revision,
        theme: props.theme,
    });
    form.resetAndClearErrors();
}

// Saving another palette raises the shared revision: follow it, and keep
// unsaved edits of this palette (palettes never overwrite each other).
watch(
    () => props.revision,
    (revision) => {
        if (form.isDirty) {
            form.revision = revision;
            form.clearErrors('revision');
        } else {
            syncSavedColors();
        }
    },
);

function loadCurrentColors(): void {
    reloading.value = true;
    router.reload({
        only: ['timeline_colors'],
        onSuccess: syncSavedColors,
        onFinish: () => {
            reloading.value = false;
        },
    });
}

function applyDefaults(): void {
    form.colors = { ...props.defaults };
}

function saveColors(): void {
    if (!validColors.value || form.errors.revision || reloading.value) {
        return;
    }

    form.patch('/settings/timeline-colors', {
        preserveScroll: true,
        onSuccess: syncSavedColors,
    });
}
</script>

<template>
    <div
        class="space-y-6"
        data-timeline-colors-settings
        :data-timeline-theme="theme ?? 'classic'"
    >
        <form class="space-y-5" novalidate @submit.prevent="saveColors">
            <fieldset
                :disabled="form.processing || reloading"
                class="divide-y rounded-lg border"
            >
                <legend class="sr-only">{{ t('Timeline colors') }}</legend>
                <div
                    v-for="status in statuses"
                    :key="status"
                    class="space-y-2 px-4 py-3"
                >
                    <Label :for="`timeline-color-${status}`">
                        {{ t(timelineStatusLabels[status]) }}
                    </Label>
                    <div class="flex flex-wrap items-center gap-2">
                        <PopoverRoot>
                            <PopoverTrigger as-child>
                                <Button
                                    type="button"
                                    variant="outline"
                                    class="h-11 gap-1.5 px-2.5 duration-[350ms] motion-reduce:transition-none"
                                    :aria-label="
                                        t('Choose a color for :status', {
                                            status: t(
                                                timelineStatusLabels[status],
                                            ),
                                        })
                                    "
                                >
                                    <span
                                        class="size-5 rounded border transition-colors duration-[350ms] motion-reduce:transition-none"
                                        :class="timelineStatusClasses[status]"
                                        :style="previewStyle(status)"
                                        aria-hidden="true"
                                    />
                                    <ChevronDown aria-hidden="true" />
                                </Button>
                            </PopoverTrigger>
                            <PopoverPortal>
                                <PopoverContent
                                    align="start"
                                    :side-offset="6"
                                    :aria-label="
                                        t('Choose a color for :status', {
                                            status: t(
                                                timelineStatusLabels[status],
                                            ),
                                        })
                                    "
                                    class="z-50 grid w-[22rem] max-w-[calc(100vw-2rem)] grid-cols-10 gap-1.5 rounded-lg border bg-popover p-3 text-popover-foreground shadow-lg duration-[350ms] ease-out data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:animate-in data-[state=open]:fade-in-0 motion-reduce:animate-none"
                                >
                                    <PopoverClose
                                        v-for="color in swatches"
                                        :key="color"
                                        as-child
                                    >
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="icon"
                                            class="aspect-square size-auto w-full rounded-md duration-[350ms] hover:scale-110 hover:shadow-md motion-reduce:transition-none"
                                            data-color-swatch
                                            :style="timelineColorStyle(color)"
                                            :title="color"
                                            :aria-label="
                                                t('Use color :color', { color })
                                            "
                                            :aria-pressed="
                                                form.colors[
                                                    status
                                                ].toUpperCase() === color
                                            "
                                            @click="form.colors[status] = color"
                                        >
                                            <Check
                                                v-if="
                                                    form.colors[
                                                        status
                                                    ].toUpperCase() === color
                                                "
                                                aria-hidden="true"
                                            />
                                        </Button>
                                    </PopoverClose>
                                    <label
                                        class="col-span-10 mt-1 flex cursor-pointer items-center gap-2 rounded-md border px-2 py-1.5 text-sm hover:bg-accent"
                                    >
                                        <input
                                            type="color"
                                            class="size-7 cursor-pointer rounded border-0 bg-transparent p-0"
                                            :value="
                                                isTimelineColor(
                                                    form.colors[status],
                                                )
                                                    ? form.colors[
                                                          status
                                                      ].toLowerCase()
                                                    : '#000000'
                                            "
                                            :aria-label="
                                                t('Any color for :status', {
                                                    status: t(
                                                        timelineStatusLabels[
                                                            status
                                                        ],
                                                    ),
                                                })
                                            "
                                            @input="
                                                form.colors[status] = (
                                                    $event.target as HTMLInputElement
                                                ).value.toUpperCase()
                                            "
                                        />
                                        {{ t('Any color (RGB)') }}
                                    </label>
                                </PopoverContent>
                            </PopoverPortal>
                        </PopoverRoot>
                        <Input
                            :id="`timeline-color-${status}`"
                            v-model="form.colors[status]"
                            class="h-11 w-28 font-mono uppercase duration-[350ms] motion-reduce:transition-none"
                            autocomplete="off"
                            autocapitalize="characters"
                            :spellcheck="false"
                            maxlength="7"
                            placeholder="#RRGGBB"
                            :aria-invalid="Boolean(colorError(status))"
                            :aria-describedby="
                                colorError(status)
                                    ? `timeline-color-${status}-error`
                                    : undefined
                            "
                        />
                        <span
                            class="timeline-occupancy-preview inline-flex min-h-7 items-center rounded-sm border px-2 text-xs font-semibold transition-colors duration-[350ms] motion-reduce:transition-none"
                            :class="timelineStatusClasses[status]"
                            :style="previewStyle(status)"
                            :data-timeline-color-preview="status"
                        >
                            {{ t(timelineStatusLabels[status]) }}
                        </span>
                    </div>
                    <InputError
                        :id="`timeline-color-${status}-error`"
                        :message="colorError(status)"
                    />
                </div>
            </fieldset>
            <InputError
                :message="
                    form.errors.colors ? t(form.errors.colors) : undefined
                "
            />
            <div v-if="form.errors.revision" class="space-y-2" role="alert">
                <InputError :message="t(form.errors.revision)" />
                <Button
                    type="button"
                    variant="outline"
                    :disabled="reloading"
                    @click="loadCurrentColors"
                >
                    {{ t('Load current colors') }}
                </Button>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <Button
                    type="submit"
                    :disabled="
                        form.processing ||
                        reloading ||
                        !validColors ||
                        Boolean(form.errors.revision)
                    "
                >
                    <Save />{{ t('Save colors') }}
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    :disabled="form.processing || reloading"
                    @click="applyDefaults"
                >
                    <RotateCcw />{{ t('Reset colors') }}
                </Button>
                <Transition
                    enter-active-class="transition-opacity duration-300"
                    leave-active-class="transition-opacity duration-300"
                    enter-from-class="opacity-0"
                    leave-to-class="opacity-0"
                >
                    <p
                        v-if="form.recentlySuccessful"
                        class="text-sm text-muted-foreground"
                        role="status"
                    >
                        {{ t('Saved.') }}
                    </p>
                </Transition>
                <Button as-child variant="ghost">
                    <Link href="/timeline"
                        ><ArrowLeft />{{ t('Back to timeline') }}</Link
                    >
                </Button>
            </div>
        </form>
    </div>
</template>
