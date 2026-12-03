<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Check, ChevronDown, RotateCcw, Save } from '@lucide/vue';
import {
    PopoverClose,
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
} from 'reka-ui';
import { computed, ref } from 'vue';
import Heading from '@/components/Heading.vue';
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

const props = defineProps<{
    colors: Colors;
    defaults: Colors;
    revision: number;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Settings', href: '/settings' },
            { title: 'Timeline colors', href: '/settings/timeline-colors' },
        ],
    },
});

const { t } = useLocale();
const statuses = Object.keys(props.defaults) as TimelineOccupancyStatus[];
const swatches = [
    '#FDE68A',
    '#FCA5A5',
    '#FBCFE8',
    '#DDD6FE',
    '#2563EB',
    '#67E8F9',
    '#86EFAC',
    '#D9F99D',
    '#F1F5F9',
    '#64748B',
    '#1E293B',
    '#FFFFFF',
];
const form = useForm({ colors: { ...props.colors }, revision: props.revision });
const reloading = ref(false);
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
    form.defaults({ colors: { ...props.colors }, revision: props.revision });
    form.resetAndClearErrors();
}

function loadCurrentColors(): void {
    reloading.value = true;
    router.reload({
        only: ['colors', 'revision'],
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
    <Head :title="t('Timeline colors')" />
    <div class="space-y-6" data-timeline-colors-settings>
        <Heading
            variant="small"
            title="Timeline colors"
            description="Choose the status colors shown to everyone who uses the timeline."
        />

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
                                        :style="
                                            timelineColorStyle(
                                                form.colors[
                                                    status
                                                ].toUpperCase() !==
                                                    defaults[status]
                                                    ? form.colors[status]
                                                    : undefined,
                                            )
                                        "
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
                                    class="z-50 grid grid-cols-4 gap-2 rounded-lg border bg-popover p-3 text-popover-foreground shadow-lg duration-[350ms] ease-out data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:animate-in data-[state=open]:fade-in-0 motion-reduce:animate-none"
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
                                            class="size-10 duration-[350ms] hover:shadow-md motion-reduce:transition-none"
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
                            class="inline-flex min-h-7 items-center rounded-sm border px-2 text-xs font-semibold transition-colors duration-[350ms] motion-reduce:transition-none"
                            :class="timelineStatusClasses[status]"
                            :style="
                                timelineColorStyle(
                                    form.colors[status].toUpperCase() !==
                                        defaults[status]
                                        ? form.colors[status]
                                        : undefined,
                                )
                            "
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
                        !form.isDirty ||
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
                <Button as-child variant="ghost">
                    <Link href="/timeline"
                        ><ArrowLeft />{{ t('Back to timeline') }}</Link
                    >
                </Button>
            </div>
        </form>
    </div>
</template>
