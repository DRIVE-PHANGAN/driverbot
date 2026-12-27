<script setup lang="ts">
import {
    Banknote,
    CalendarRange,
    Check,
    Eye,
    ExternalLink,
    Flag,
    Pencil,
    Play,
    SquareCheckBig,
    XCircle,
} from '@lucide/vue';
import type { Component } from 'vue';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { useLocale } from '@/composables/useLocale';
import type {
    BookingDetail,
    BookingWindowAction,
    TimelineBookingMenuPick,
} from '@/types';

/*
 * Quick actions for one booking, opened on a timeline bar with the right mouse
 * button or a long press (phone, iPad). It reads the booking's allowed actions
 * from the same endpoint as the booking window and only offers those.
 */
const props = defineProps<{
    open: boolean;
    publicId: string | null;
    x: number;
    y: number;
}>();
const emit = defineEmits<{
    'update:open': [open: boolean];
    pick: [pick: TimelineBookingMenuPick];
}>();
const { t } = useLocale();

const menu = ref<HTMLElement | null>(null);
const position = ref({ left: 0, top: 0 });
const actions = ref<BookingDetail['actions'] | null>(null);
const canManage = ref(false);
const loading = ref(false);
let request = 0;

type Item = {
    key: string;
    label: string;
    icon: Component;
    pick: TimelineBookingMenuPick;
    danger?: boolean;
};

const items = computed<Item[]>(() => {
    const list: Item[] = [
        {
            key: 'view',
            label: 'Booking details',
            icon: Eye,
            pick: { kind: 'view' },
        },
    ];
    const allowed = actions.value;

    if (canManage.value && allowed) {
        list.push({
            key: 'edit',
            label: 'Edit booking',
            icon: Pencil,
            pick: { kind: 'edit', action: null },
        });
        const action = (
            key: BookingWindowAction,
            label: string,
            icon: Component,
            danger = false,
        ): void => {
            list.push({
                key,
                label,
                icon,
                danger,
                pick: { kind: 'edit', action: key },
            });
        };

        if (allowed.approve) {
            action('approve', 'Approve', Check);
        }

        if (allowed.activate) {
            action('activate', 'Start rental', Play);
        }

        if (allowed.complete) {
            action('complete', 'Complete', SquareCheckBig);
        }

        if (allowed.change_dates) {
            action('dates', 'Change dates', CalendarRange);
        }

        if (allowed.override_price) {
            action('price', 'Price', Banknote);
        }

        if (allowed.no_show) {
            action('no_show', 'No-show', Flag);
        }

        if (allowed.cancel) {
            action('cancel', 'Cancel booking', XCircle, true);
        }
    }

    list.push({
        key: 'page',
        label: 'Open booking',
        icon: ExternalLink,
        pick: { kind: 'page' },
    });

    return list;
});

async function load(publicId: string): Promise<void> {
    const current = ++request;
    actions.value = null;
    canManage.value = false;
    loading.value = true;

    try {
        const response = await fetch(
            `/timeline/bookings/${encodeURIComponent(publicId)}`,
            {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
            },
        );

        if (!response.ok) {
            throw new Error(String(response.status));
        }

        const data = (await response.json()) as {
            detail: { actions?: BookingDetail['actions'] };
            can_manage: boolean;
        };

        if (current === request) {
            canManage.value = data.can_manage;
            actions.value = data.detail.actions ?? null;
        }
    } catch {
        // The menu still offers the details and the booking page.
    } finally {
        if (current === request) {
            loading.value = false;
        }
    }
}

async function place(): Promise<void> {
    position.value = { left: props.x, top: props.y };
    await nextTick();
    const box = menu.value?.getBoundingClientRect();

    if (!box) {
        return;
    }

    const margin = 8;
    position.value = {
        left: Math.max(
            margin,
            Math.min(props.x, window.innerWidth - box.width - margin),
        ),
        top: Math.max(
            margin,
            Math.min(props.y, window.innerHeight - box.height - margin),
        ),
    };
}

function close(): void {
    emit('update:open', false);
}

function choose(item: Item): void {
    emit('pick', item.pick);
    close();
}

function onPointerDown(event: PointerEvent): void {
    if (menu.value && !menu.value.contains(event.target as Node)) {
        close();
    }
}

function onKey(event: KeyboardEvent): void {
    if (event.key === 'Escape') {
        close();
    }
}

function listen(on: boolean): void {
    if (on) {
        document.addEventListener('pointerdown', onPointerDown, true);
        document.addEventListener('keydown', onKey);
        window.addEventListener('resize', close);
        window.addEventListener('scroll', close, true);

        return;
    }

    document.removeEventListener('pointerdown', onPointerDown, true);
    document.removeEventListener('keydown', onKey);
    window.removeEventListener('resize', close);
    window.removeEventListener('scroll', close, true);
}

watch(
    () => [props.open, props.publicId, props.x, props.y] as const,
    async ([open, publicId]) => {
        listen(false);

        if (!open || !publicId) {
            return;
        }

        void load(publicId);
        await place();
        // Listen after the opening gesture so it does not close the menu.
        window.setTimeout(() => {
            if (props.open) {
                listen(true);
                menu.value?.querySelector<HTMLElement>('button')?.focus();
            }
        });
    },
    { immediate: true },
);
// The list grows when the actions arrive: keep it inside the screen.
watch(items, () => {
    if (props.open) {
        void place();
    }
});
onBeforeUnmount(() => listen(false));
</script>

<template>
    <Teleport to="body">
        <div
            v-if="open && publicId"
            ref="menu"
            role="menu"
            class="fixed z-[60] min-w-52 overflow-hidden rounded-lg border bg-popover p-1 text-sm text-popover-foreground shadow-lg"
            :style="{ left: `${position.left}px`, top: `${position.top}px` }"
            data-timeline-booking-menu
            @contextmenu.prevent
        >
            <button
                v-for="item in items"
                :key="item.key"
                type="button"
                role="menuitem"
                class="flex w-full items-center gap-2 rounded-md px-2.5 py-2 text-left outline-none hover:bg-accent focus-visible:bg-accent"
                :class="item.danger ? 'text-destructive' : ''"
                :data-menu-action="item.key"
                @click="choose(item)"
            >
                <component
                    :is="item.icon"
                    class="size-4 shrink-0 opacity-80"
                    aria-hidden="true"
                />
                {{ t(item.label) }}
            </button>
            <p
                v-if="loading"
                class="px-2.5 py-1.5 text-xs text-muted-foreground"
                role="status"
            >
                {{ t('Loading...') }}
            </p>
        </div>
    </Teleport>
</template>
