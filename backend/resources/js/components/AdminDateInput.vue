<script setup lang="ts">
import { CalendarDays, ChevronLeft, ChevronRight } from '@lucide/vue';
import type { HTMLAttributes } from 'vue';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { useLocale } from '@/composables/useLocale';
import { cn } from '@/lib/utils';

// The admin's own calendar: the same look on every computer, in the admin's
// language, instead of the browser's date popup. The value stays ISO
// (YYYY-MM-DD), so forms and the server see exactly what they saw before.

defineOptions({
    inheritAttrs: false,
});

const props = withDefaults(
    defineProps<{
        modelValue: string;
        disabled?: boolean;
        min?: string;
        max?: string;
        required?: boolean;
        class?: HTMLAttributes['class'];
    }>(),
    {
        disabled: false,
        required: false,
    },
);

const emit = defineEmits<{
    'update:modelValue': [value: string];
}>();

const { locale, t } = useLocale();
const intlLocale = computed(() => (locale.value === 'ru' ? 'ru-RU' : 'en-GB'));

const trigger = ref<HTMLButtonElement | null>(null);
const panel = ref<HTMLDivElement | null>(null);
const open = ref(false);
const placement = ref({ up: false, right: false });
const view = ref(monthOf(props.modelValue || todayIso()));

function pad(value: number): string {
    return String(value).padStart(2, '0');
}

function iso(year: number, month: number, day: number): string {
    return `${year}-${pad(month + 1)}-${pad(day)}`;
}

function todayIso(): string {
    const now = new Date();

    return iso(now.getFullYear(), now.getMonth(), now.getDate());
}

function monthOf(value: string): { year: number; month: number } {
    const [year, month] = value.split('-').map(Number);

    return Number.isFinite(year) && Number.isFinite(month)
        ? { year, month: month - 1 }
        : monthOf(todayIso());
}

const label = computed(() => {
    if (!props.modelValue) {
        return '';
    }

    const [year, month, day] = props.modelValue.split('-').map(Number);

    return new Intl.DateTimeFormat(intlLocale.value, {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    }).format(new Date(year, month - 1, day));
});

const title = computed(() =>
    new Intl.DateTimeFormat(intlLocale.value, {
        month: 'long',
        year: 'numeric',
    }).format(new Date(view.value.year, view.value.month, 1)),
);

const weekdays = computed(() => {
    const format = new Intl.DateTimeFormat(intlLocale.value, {
        weekday: 'short',
    });

    // 5 Jan 2026 is a Monday.
    return Array.from({ length: 7 }, (_, index) =>
        format.format(new Date(2026, 0, 5 + index)).replace('.', ''),
    );
});

const days = computed(() => {
    const { year, month } = view.value;
    const first = new Date(year, month, 1);
    const offset = (first.getDay() + 6) % 7;

    return Array.from({ length: 42 }, (_, index) => {
        const date = new Date(year, month, 1 - offset + index);
        const value = iso(date.getFullYear(), date.getMonth(), date.getDate());

        return {
            value,
            day: date.getDate(),
            outside: date.getMonth() !== month,
            disabled:
                (!!props.min && value < props.min) ||
                (!!props.max && value > props.max),
            weekend: date.getDay() === 0 || date.getDay() === 6,
        };
    });
});

function shiftMonth(step: number): void {
    const date = new Date(view.value.year, view.value.month + step, 1);
    view.value = { year: date.getFullYear(), month: date.getMonth() };
}

// Opens under the field (inside the same dialog, so clicks never close it),
// above it when there is no room below, right-aligned near the right edge.
function place(): void {
    const box = trigger.value?.getBoundingClientRect();

    if (!box) {
        return;
    }

    const height = panel.value?.offsetHeight ?? 360;
    placement.value = {
        up:
            box.bottom + height + 8 > window.innerHeight &&
            box.top > height + 8,
        right: box.left + 296 + 8 > window.innerWidth,
    };
}

async function show(): Promise<void> {
    if (props.disabled) {
        return;
    }

    view.value = monthOf(props.modelValue || todayIso());
    open.value = true;
    place();
    await nextTick();
    place();
    panel.value
        ?.querySelector<HTMLButtonElement>(
            '[data-selected="true"], [data-today="true"]',
        )
        ?.focus({ preventScroll: true });
}

function close(focusTrigger = false): void {
    open.value = false;

    if (focusTrigger) {
        trigger.value?.focus({ preventScroll: true });
    }
}

function pick(value: string): void {
    emit('update:modelValue', value);
    close(true);
}

function onPointer(event: PointerEvent): void {
    const target = event.target as Node;

    if (!panel.value?.contains(target) && !trigger.value?.contains(target)) {
        close();
    }
}

function onKey(event: KeyboardEvent): void {
    if (event.key === 'Escape') {
        event.stopPropagation();
        close(true);
    }
}

watch(open, (isOpen) => {
    if (isOpen) {
        document.addEventListener('pointerdown', onPointer, true);
        window.addEventListener('resize', place);
    } else {
        document.removeEventListener('pointerdown', onPointer, true);
        window.removeEventListener('resize', place);
    }
});

onBeforeUnmount(() => close());
</script>

<template>
    <div :class="cn('relative min-w-0', props.class)">
        <button
            ref="trigger"
            v-bind="$attrs"
            type="button"
            :disabled="disabled"
            :aria-expanded="open"
            aria-haspopup="dialog"
            :data-value="modelValue"
            class="admin-date-input flex h-9 w-full cursor-pointer items-center rounded-md border border-input bg-background py-1 pr-10 pl-3 text-left text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50"
            :class="{ 'text-muted-foreground': !modelValue }"
            @click="open ? close() : show()"
            @keydown.down.prevent="show"
        >
            <span class="truncate">{{ label || t('Select a date') }}</span>
        </button>
        <input
            v-if="required"
            class="pointer-events-none absolute inset-0 opacity-0"
            tabindex="-1"
            aria-hidden="true"
            :value="modelValue"
            required
        />
        <CalendarDays
            class="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-muted-foreground"
        />
        <div
            v-if="open"
            ref="panel"
            role="dialog"
            :aria-label="t('Select a date')"
            class="admin-calendar"
            :class="{ 'is-up': placement.up, 'is-right': placement.right }"
            @keydown="onKey"
        >
            <div class="admin-calendar-head">
                <button
                    type="button"
                    class="admin-calendar-nav"
                    :aria-label="t('Previous month')"
                    @click="shiftMonth(-1)"
                >
                    <ChevronLeft class="size-4" />
                </button>
                <span class="admin-calendar-title">{{ title }}</span>
                <button
                    type="button"
                    class="admin-calendar-nav"
                    :aria-label="t('Next month')"
                    @click="shiftMonth(1)"
                >
                    <ChevronRight class="size-4" />
                </button>
            </div>
            <div class="admin-calendar-grid">
                <span
                    v-for="weekday in weekdays"
                    :key="weekday"
                    class="admin-calendar-weekday"
                    >{{ weekday }}</span
                >
                <button
                    v-for="cell in days"
                    :key="cell.value"
                    type="button"
                    class="admin-calendar-day"
                    :class="{
                        'is-outside': cell.outside,
                        'is-weekend': cell.weekend,
                    }"
                    :disabled="cell.disabled"
                    :data-selected="cell.value === modelValue"
                    :data-today="cell.value === todayIso()"
                    :aria-pressed="cell.value === modelValue"
                    @click="pick(cell.value)"
                >
                    {{ cell.day }}
                </button>
            </div>
            <div class="admin-calendar-foot">
                <button
                    v-if="!required && modelValue"
                    type="button"
                    class="admin-calendar-link"
                    @click="pick('')"
                >
                    {{ t('Clear') }}
                </button>
                <span v-else />
                <button
                    type="button"
                    class="admin-calendar-link is-accent"
                    @click="pick(todayIso())"
                >
                    {{ t('Today') }}
                </button>
            </div>
        </div>
    </div>
</template>
