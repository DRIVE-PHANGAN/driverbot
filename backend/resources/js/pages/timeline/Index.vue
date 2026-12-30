<script setup lang="ts">
import { Head, Link, router, useRemember } from '@inertiajs/vue3';
import {
    ArrowLeftRight,
    CalendarDays,
    ChevronLeft,
    ChevronRight,
    ChevronDown,
    Expand,
    FilterX,
    Image as ImageIcon,
    ImageOff,
    Minus,
    Minimize,
    Palette,
    Plus,
    X,
} from '@lucide/vue';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    reactive,
    ref,
    unref,
    watch,
} from 'vue';
import AdminDateInput from '@/components/AdminDateInput.vue';
import AdminSelect from '@/components/AdminSelect.vue';
import TimelineBookingSheet from '@/components/timeline/TimelineBookingSheet.vue';
import TimelineBookingMenu from '@/components/timeline/TimelineBookingMenu.vue';
import TimelineBookingPeek from '@/components/timeline/TimelineBookingPeek.vue';
import TimelineMaintenanceDialog from '@/components/timeline/TimelineMaintenanceDialog.vue';
import TimelineVehicleName from '@/components/timeline/TimelineVehicleName.vue';
import TimelineVehicleInfo from '@/components/timeline/TimelineVehicleInfo.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';
import { useAdminStyle } from '@/composables/useAdminStyle';
import { getActiveLocale, useLocale } from '@/composables/useLocale';
import { lockBodyScroll } from '@/lib/bodyScrollLock';
import { formatDateTime } from '@/lib/bookings';
import { timelineEscapeAction } from '@/lib/timelineInteraction';
import {
    timelineTouchPair,
    timelineZoom,
    timelineZoomDay,
    timelineZoomLimits,
    timelineZoomScroll,
    timelineZoomTop,
} from '@/lib/timelineZoom';
import {
    timelineAnchorScroll,
    timelineBookingGeometry,
    timelineDayWidth,
    timelineGridWidth,
    timelineOccupancyLayout,
    timelinePointerMoved,
    timelineRowHeight,
    timelineScaledVehicleWidth,
    timelineVisibleDay,
} from '@/lib/timelineGeometry';
import {
    timelineColorStyle,
    timelineEntryLabel,
    timelineEntryTitle,
    timelineHasHistoryAt,
    timelineStatusClasses,
    timelineStatusLabels,
} from '@/lib/timeline';
import {
    filterTimelineRows,
    timelineVehicleModels,
    timelineVisibleStats,
    occupancyLanes,
    timelineHistoryColor,
    timelineMonthBands,
    vehicleNameLines,
    vehicleNameParts,
    vehicleRowColor,
} from '@/lib/timelinePresentation';
import type { TimelineOccupancyPlacement } from '@/lib/timelinePresentation';
import {
    shiftTimelineRange,
    timelineQuickRangeDays,
    timelineRangeFromToday,
} from '@/lib/timelinePeriod';
import type { TimelineQuickRangeDays } from '@/lib/timelinePeriod';
import type {
    BookingWindowAction,
    TimelineBookingMenuPick,
    TimelineData,
    TimelineBookingSelection,
    TimelineFilters,
    TimelineOccupancy,
    TimelineOptions,
    TimelineStatusColors,
    TimelineVehicle,
} from '@/types';

const props = defineProps<{
    timeline: TimelineData;
    filters: TimelineFilters;
    options: TimelineOptions;
    status_colors?: TimelineStatusColors;
    theme_status_colors?: Partial<Record<string, TimelineStatusColors>>;
}>();

// Status colours of the admin design style in use: Classic uses its own
// palette (overrides of the CSS defaults), each dark style a full palette.
const { adminStyle } = useAdminStyle();
const statusColors = computed<TimelineStatusColors | undefined>(() =>
    adminStyle.value === 'classic'
        ? props.status_colors
        : (props.theme_status_colors?.[adminStyle.value] ??
          props.status_colors),
);

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Timeline', href: '/timeline' }],
    },
});

const viewportWidth = ref(1024);
const longestNameWidth = ref(0);
const longestStackedNameWidth = ref(0);
const narrowVehicleColumn = ref(false);
// Bike icon that pops up on row hover. Can be switched off (kept per device);
// off by default on touch screens, where a tap would show it over the days.
const rowIconsKey = 'timeline.rowIcons';
const rowIcons = ref(true);
const zoom = ref(1);
const timelineHeaderRangeDays = timelineQuickRangeDays.filter(
    (days) => days !== 45,
);
const display = useRemember(
    {
        filtersOpen: true,
        compact: true,
        customRange: false,
        dayWidth: 48,
    },
    'Timeline:display',
);
const vehicleHeaderHeight = computed(() => Math.max(80, 96 * zoom.value));
const vehicleColumnWidth = computed(() =>
    timelineScaledVehicleWidth(
        narrowVehicleColumn.value
            ? longestStackedNameWidth.value
            : longestNameWidth.value,
        zoom.value,
        narrowVehicleColumn.value,
    ),
);
const dayWidth = computed(() =>
    Math.max(24, timelineDayWidth(unref(display).dayWidth) * zoom.value),
);
const zoomPercent = computed(() => Math.round(zoom.value * 100));
const zoomStyles = computed(() => ({ '--timeline-zoom': zoom.value }));
const localizedDates = computed(() =>
    props.timeline.dates.map((day) => ({
        ...day,
        weekdayIndex: new Date(`${day.date}T00:00:00Z`).getUTCDay(),
        month: new Intl.DateTimeFormat(getActiveLocale(), {
            month: 'long',
            timeZone: 'UTC',
        }).format(new Date(day.date)),
        weekday: new Intl.DateTimeFormat(getActiveLocale(), {
            weekday: 'short',
            timeZone: 'UTC',
        }).format(new Date(day.date)),
    })),
);
const monthBands = computed(() => timelineMonthBands(localizedDates.value));
// Mondays (after the first day) start a week: a thin line through the grid.
const weekStarts = computed(
    () =>
        new Set(
            props.timeline.dates.flatMap((date, index) =>
                index > 0 &&
                new Date(`${date.date}T00:00:00Z`).getUTCDay() === 1
                    ? [index]
                    : [],
            ),
        ),
);
const timelineHead = ref<HTMLElement | null>(null);
const timelineBody = ref<HTMLElement | null>(null);
let visibleDay = 0;
let restoringScroll = false;
let restoreRevision = 0;
let resizeObserver: ResizeObserver | undefined;
const vehicleInfoOpen = ref(false);
// Operators see the schedule; fleet edits and maintenance blocks stay with the owner.
const { canManage } = useAdminCapabilities();
let pointerGesture: {
    id: number;
    x: number;
    y: number;
    moved: boolean;
} | null = null;
let mousePan: {
    id: number;
    x: number;
    y: number;
    scrollLeft: number;
    scrollTop: number;
    active: boolean;
} | null = null;
let suppressPointerClick = false;
let pinchOwned = false;
let pinch: {
    ids: number[];
    distance: number;
    zoom: number;
    day: number;
    contentY: number;
    rowAnchor: { id: number; fraction: number } | null;
} | null = null;
let zoomAnchor: {
    day: number;
    x: number;
    y: number;
    contentY: number;
    rowAnchor: { id: number; fraction: number } | null;
} | null = null;
function syncHorizontal(event: Event, target: HTMLElement | null): void {
    const source = event.currentTarget as HTMLElement;

    if (restoringScroll) {
        return;
    }

    visibleDay = timelineVisibleDay(source.scrollLeft, dayWidth.value);

    if (target && target.scrollLeft !== source.scrollLeft) {
        target.scrollLeft = source.scrollLeft;
    }
}
// Hover highlight of a day column, its date head and its month. Kept out of
// Vue state on purpose: a reactive index re-rendered every cell of the grid
// (vehicles x days) on each pointer move, which made the timeline lag.
let hoveredColumn: number | null = null;
let hoveredMonth: string | null = null;

function setHoveredMonth(month: string | null): void {
    if (month === hoveredMonth) {
        return;
    }

    hoveredMonth = month;
    timelineContainer.value
        ?.querySelectorAll<HTMLElement>('[data-month-band]')
        .forEach((band) =>
            band.classList.toggle(
                'timeline-month-hover',
                month !== null && band.dataset.monthBand === month,
            ),
        );
}

function setHoveredColumn(index: number | null): void {
    if (index === hoveredColumn) {
        return;
    }

    const root = timelineContainer.value;

    if (root && hoveredColumn !== null) {
        root.querySelectorAll(`[data-day-index="${hoveredColumn}"]`).forEach(
            (element) =>
                element.classList.remove(
                    'timeline-day-column-hover',
                    'timeline-date-hover',
                ),
        );
    }

    if (root && index !== null) {
        root.querySelectorAll(`[data-day-index="${index}"]`).forEach(
            (element) =>
                element.classList.add(
                    element.classList.contains('timeline-date-head')
                        ? 'timeline-date-hover'
                        : 'timeline-day-column-hover',
                ),
        );
    }

    hoveredColumn = index;
    setHoveredMonth(
        index === null
            ? null
            : (props.timeline.dates[index]?.date.slice(0, 7) ?? null),
    );
}
const loading = ref(false);
const isFullscreen = ref(false);
const timelineContainer = ref<HTMLElement | null>(null);
const rangeError = ref('');
const selectionError = ref('');
const bookingSheetOpen = ref(false);
const maintenanceMode = ref(false);
const maintenanceSheetOpen = ref(false);
const selectedMaintenance = ref<TimelineOccupancy | null>(null);
const bookingSelection = ref<TimelineBookingSelection | null>(null);
const rangeSelection = ref<{
    vehicleId: number;
    vehicleName: string;
    startsOn: string;
    startIndex: number;
} | null>(null);
const hoveredCell = ref<{
    vehicleId: number;
    index: number;
} | null>(null);
const filterState = reactive<TimelineFilters>({ ...props.filters });
const { t } = useLocale();
const vehicleNameSearch = ref('');
const vehicleModelFilter = ref('');
const vehicleModelOptions = computed(() => {
    const models = timelineVehicleModels(props.timeline.rows);

    return [
        { value: '', label: t('All models') },
        ...models.map((model) => ({ value: model, label: model })),
    ];
});
const visibleTimelineRows = computed(() => {
    return filterTimelineRows(
        props.timeline.rows,
        vehicleNameSearch.value,
        vehicleModelFilter.value,
    );
});
const visibleStats = computed(() =>
    timelineVisibleStats(visibleTimelineRows.value),
);
watch(vehicleModelOptions, (options) => {
    if (!options.some((option) => option.value === vehicleModelFilter.value)) {
        vehicleModelFilter.value = '';
    }
});
watch([vehicleNameSearch, vehicleModelFilter], () => {
    clearTimelineSelection();
    setHoveredColumn(null);
});
let releaseBodyScroll: (() => void) | undefined;

watch(
    () => props.filters,
    (filters) => Object.assign(filterState, filters),
    { deep: true },
);

watch(isFullscreen, (fullscreen) => {
    releaseBodyScroll?.();
    releaseBodyScroll = fullscreen ? lockBodyScroll(document) : undefined;
});

const gridWidth = computed(() =>
    timelineGridWidth(
        vehicleColumnWidth.value,
        props.timeline.dates.length,
        dayWidth.value,
    ),
);

watch([dayWidth, vehicleColumnWidth, isFullscreen, viewportWidth], async () => {
    const revision = ++restoreRevision;
    const anchor = visibleDay;
    const gestureAnchor = zoomAnchor;
    zoomAnchor = null;
    restoringScroll = true;
    await nextTick();

    if (revision !== restoreRevision) {
        return;
    }

    const body = timelineBody.value;

    if (body) {
        const scrollLeft = gestureAnchor
            ? timelineZoomScroll(
                  gestureAnchor.day,
                  gestureAnchor.x,
                  vehicleColumnWidth.value,
                  dayWidth.value,
                  gridWidth.value,
                  body.clientWidth,
              )
            : timelineAnchorScroll(
                  anchor,
                  dayWidth.value,
                  gridWidth.value,
                  body.clientWidth,
              );
        body.scrollLeft = scrollLeft;

        if (gestureAnchor) {
            const anchoredRow = gestureAnchor.rowAnchor
                ? body.querySelector<HTMLElement>(
                      `[data-timeline-vehicle="${gestureAnchor.rowAnchor.id}"]`,
                  )
                : null;
            body.scrollTop =
                anchoredRow && gestureAnchor.rowAnchor
                    ? anchoredRow.offsetTop +
                      anchoredRow.offsetHeight *
                          gestureAnchor.rowAnchor.fraction -
                      gestureAnchor.y
                    : timelineZoomTop(
                          gestureAnchor.contentY,
                          gestureAnchor.y,
                          zoom.value,
                          body.scrollHeight,
                          body.clientHeight,
                      );
        }

        if (timelineHead.value) {
            timelineHead.value.scrollLeft = scrollLeft;
        }

        visibleDay = timelineVisibleDay(scrollLeft, dayWidth.value);
    }

    // Keep generated scroll events from re-anchoring during the same frame.
    requestAnimationFrame(() => {
        if (revision === restoreRevision) {
            restoringScroll = false;
        }
    });
});

function changeZoom(direction: -1 | 0 | 1): void {
    zoom.value = timelineZoom(
        direction === 0
            ? 1
            : Math.round((zoom.value + direction * 0.05) * 100) / 100,
    );
}

function measureVehicleNames(): void {
    const name = timelineBody.value?.querySelector('.timeline-name');

    if (!name) {
        return;
    }

    const context = document.createElement('canvas').getContext('2d');

    if (!context) {
        return;
    }

    const style = getComputedStyle(name);
    // Measure the unscaled 12px name font. Zoom is applied to the complete grid.
    // All customer Timeline names use Rajdhani 700; geometry reserves the
    // separate unscaled accessible info target rather than scaling the DOM.
    context.font = `700 12px ${style.fontFamily}`;
    longestStackedNameWidth.value = Math.max(
        0,
        ...props.timeline.rows.map((row) => {
            const lines = vehicleNameLines(row.name);

            return Math.max(
                context.measureText(lines.model).width,
                context.measureText(lines.details).width,
            );
        }),
    );
    longestNameWidth.value = Math.max(
        0,
        ...props.timeline.rows.map(
            (row) => context.measureText(row.name).width,
        ),
    );
}

function startTimelineTouch(event: TouchEvent): void {
    const surface = event.currentTarget as HTMLElement;
    // Both contacts must originate inside this grid, never an outside control.
    const touches = Array.from(event.touches);

    if (
        touches.length !== 2 ||
        touches.some(
            (touch) =>
                !(touch.target instanceof Node) ||
                !surface.contains(touch.target),
        )
    ) {
        return;
    }

    const pair = timelineTouchPair(touches);

    if (!pair || !event.cancelable) {
        return;
    }

    event.preventDefault();
    pinchOwned = true;
    suppressPointerClick = true;
    const rect = surface.getBoundingClientRect();
    const anchoredRow = Array.from(
        surface.querySelectorAll<HTMLElement>('[data-timeline-vehicle]'),
    ).find((row) => {
        const bounds = row.getBoundingClientRect();

        return pair.y >= bounds.top && pair.y < bounds.bottom;
    });
    const rowBounds = anchoredRow?.getBoundingClientRect();
    pinch = {
        ids: touches.map((touch) => touch.identifier),
        distance: pair.distance,
        zoom: zoom.value,
        day: timelineZoomDay(
            surface.scrollLeft,
            pair.x - rect.left,
            vehicleColumnWidth.value,
            dayWidth.value,
        ),
        contentY: (surface.scrollTop + pair.y - rect.top) / zoom.value,
        rowAnchor:
            anchoredRow && rowBounds
                ? {
                      id: Number(anchoredRow.dataset.timelineVehicle),
                      fraction: (pair.y - rowBounds.top) / rowBounds.height,
                  }
                : null,
    };
}

function moveTimelineTouch(event: TouchEvent): void {
    if (!pinchOwned) {
        return;
    }

    // Once claimed, do not turn the remaining finger into a tap/drag.
    if (!event.cancelable) {
        return;
    }

    event.preventDefault();
    const touches = Array.from(event.touches);
    const pair = timelineTouchPair(touches, pinch?.ids);

    if (!pinch || !pair) {
        return;
    }

    const nextZoom = timelineZoom(
        (pinch.zoom * pair.distance) / pinch.distance,
    );

    if (nextZoom === zoom.value) {
        return;
    }

    const rect = (event.currentTarget as HTMLElement).getBoundingClientRect();
    zoomAnchor = {
        day: pinch.day,
        x: pair.x - rect.left,
        y: pair.y - rect.top,
        contentY: pinch.contentY,
        rowAnchor: pinch.rowAnchor,
    };
    zoom.value = nextZoom;
}

function endTimelineTouch(event: TouchEvent): void {
    if (!pinchOwned) {
        return;
    }

    suppressPointerClick = true;

    if (event.cancelable) {
        event.preventDefault();
    }

    pinch = null;

    if (event.touches.length === 0) {
        pinchOwned = false;
    }
}

function guardGestureClick(event: MouseEvent): void {
    if (event.detail !== 0 && (pinchOwned || suppressPointerClick)) {
        event.preventDefault();
        event.stopPropagation();
    }
}

function startPointerGesture(event: PointerEvent): void {
    if (pinchOwned) {
        return;
    }

    if (event.pointerType === 'mouse') {
        const target = event.target;
        const surface = event.currentTarget as HTMLElement;

        suppressPointerClick = false;
        pointerGesture = null;
        mousePan = null;

        if (
            event.button !== 0 ||
            !(target instanceof Element) ||
            target.closest(
                'a, button:not(.timeline-day), input, select, textarea, [role="separator"]',
            )
        ) {
            return;
        }

        mousePan = {
            id: event.pointerId,
            x: event.clientX,
            y: event.clientY,
            scrollLeft: surface.scrollLeft,
            scrollTop: surface.scrollTop,
            active: false,
        };

        return;
    }

    if (pointerGesture) {
        pointerGesture.moved = true;
        suppressPointerClick = true;

        return;
    }

    suppressPointerClick = false;
    pointerGesture = {
        id: event.pointerId,
        x: event.clientX,
        y: event.clientY,
        moved: false,
    };
}

function movePointerGesture(event: PointerEvent): void {
    if (mousePan?.id === event.pointerId) {
        const surface = event.currentTarget as HTMLElement;
        const deltaX = event.clientX - mousePan.x;
        const deltaY = event.clientY - mousePan.y;

        if (!mousePan.active && Math.hypot(deltaX, deltaY) >= 5) {
            mousePan.active = true;
            suppressPointerClick = true;
            surface.classList.add('timeline-panning');
            surface.setPointerCapture(event.pointerId);
        }

        if (mousePan.active) {
            if (event.cancelable) {
                event.preventDefault();
            }

            surface.scrollLeft = mousePan.scrollLeft - deltaX;
            surface.scrollTop = mousePan.scrollTop - deltaY;
        }

        return;
    }

    if (!pointerGesture || pointerGesture.id !== event.pointerId) {
        return;
    }

    if (
        timelinePointerMoved(pointerGesture, {
            x: event.clientX,
            y: event.clientY,
        })
    ) {
        pointerGesture.moved = true;
        suppressPointerClick = true;
    }
}

function endPointerGesture(event: PointerEvent): void {
    if (mousePan?.id === event.pointerId) {
        const surface = event.currentTarget as HTMLElement;

        if (mousePan.active) {
            suppressPointerClick = true;
        }

        surface.classList.remove('timeline-panning');

        if (surface.hasPointerCapture(event.pointerId)) {
            surface.releasePointerCapture(event.pointerId);
        }

        mousePan = null;

        return;
    }

    if (pointerGesture?.id !== event.pointerId) {
        return;
    }

    suppressPointerClick =
        suppressPointerClick ||
        pinchOwned ||
        pointerGesture.moved ||
        event.type === 'pointercancel';
    pointerGesture = null;
}

function handleDateClick(
    event: MouseEvent,
    row: TimelineVehicle,
    date: string,
    index: number,
): void {
    // Keyboard activation has detail=0 and remains available after a scroll.
    if (event.detail !== 0 && (suppressPointerClick || pointerGesture?.moved)) {
        return;
    }

    selectTimelineDate(row, date, index);
}
const rangeLabel = computed(() =>
    formatRange(props.timeline.range.starts_on, props.timeline.range.ends_on),
);
const activeQuickRangeDays = computed(
    () =>
        timelineQuickRangeDays.find((days) => {
            const range = timelineRangeFromToday(
                props.timeline.range.today,
                days,
            );

            return (
                range?.startsOn === filterState.starts_on &&
                range.endsOn === filterState.ends_on
            );
        }) ?? null,
);
const filteredCategories = computed(() =>
    props.options.categories.filter(
        (category) =>
            !filterState.vehicle_type ||
            category.vehicle_type === filterState.vehicle_type,
    ),
);
const filteredVehicles = computed(() =>
    props.options.vehicles.filter(
        (vehicle) =>
            (!filterState.vehicle_type ||
                vehicle.type === filterState.vehicle_type) &&
            (!filterState.category_id ||
                vehicle.category_id === filterState.category_id),
    ),
);
const appliedTimelineHref = computed(() => timelineHref(props.filters));
const newBookingHref = computed(() => {
    const params = new URLSearchParams({
        return_to: appliedTimelineHref.value,
    });

    return `/bookings/create?${params}`;
});
const selectionPreview = computed(() => {
    const selection = rangeSelection.value;

    if (!selection) {
        return null;
    }

    const row = props.timeline.rows.find(
        (candidate) => candidate.id === selection.vehicleId,
    );
    const hovered =
        hoveredCell.value?.vehicleId === selection.vehicleId &&
        hoveredCell.value.index >= selection.startIndex
            ? hoveredCell.value
            : null;
    const endIndex = hovered?.index ?? selection.startIndex;

    return {
        vehicleId: selection.vehicleId,
        startIndex: selection.startIndex,
        endIndex,
        hasEndCandidate: hovered !== null,
        valid: row
            ? maintenanceMode.value ||
              isRangeFree(row, selection.startIndex, endIndex)
            : false,
    };
});

// Where the timeline was scrolled, so coming back from a booking lands on
// the same days and vehicles. Only for the same period and filters, and only
// for a while: an old position would be a surprise.
const positionKey = 'timeline-position';
type TimelinePosition = {
    href: string;
    left: number;
    top: number;
    page: number;
    window: number;
    savedAt: number;
};

function timelineScrollParent(): HTMLElement | null {
    return timelineContainer.value?.closest('main') ?? null;
}

function rememberTimelinePosition(): void {
    const body = timelineBody.value;

    if (!body) {
        return;
    }

    const position: TimelinePosition = {
        href: appliedTimelineHref.value,
        left: body.scrollLeft,
        top: body.scrollTop,
        page: timelineScrollParent()?.scrollTop ?? 0,
        window: window.scrollY,
        savedAt: Date.now(),
    };

    try {
        sessionStorage.setItem(positionKey, JSON.stringify(position));
    } catch {
        // Private mode or full storage: just start at the default position.
    }
}

function restoreTimelinePosition(): void {
    let position: TimelinePosition | null = null;

    try {
        position = JSON.parse(
            sessionStorage.getItem(positionKey) ?? 'null',
        ) as TimelinePosition | null;
    } catch {
        return;
    }

    if (
        !position ||
        position.href !== appliedTimelineHref.value ||
        Date.now() - position.savedAt > 30 * 60_000
    ) {
        return;
    }

    const saved = position;
    const apply = (): void => {
        const body = timelineBody.value;

        if (!body) {
            return;
        }

        body.scrollLeft = saved.left;
        body.scrollTop = saved.top;

        if (timelineHead.value) {
            timelineHead.value.scrollLeft = saved.left;
        }

        const parent = timelineScrollParent();

        if (parent) {
            parent.scrollTop = saved.page;
        }

        window.scrollTo(0, saved.window);
    };

    // Inertia resets scroll positions after a visit: apply again after it.
    requestAnimationFrame(apply);
    window.setTimeout(apply, 120);
    window.setTimeout(apply, 400);
}

onMounted(() => {
    const savedRowIcons = localStorage.getItem(rowIconsKey);
    rowIcons.value =
        savedRowIcons === null
            ? !window.matchMedia('(pointer: coarse)').matches
            : savedRowIcons === '1';

    document.addEventListener('keydown', onTimelineKeydown);
    restoreTimelinePosition();

    if (window.matchMedia('(max-width: 640px)').matches) {
        zoom.value = 0.7;
    }

    resizeObserver = new ResizeObserver((entries) => {
        viewportWidth.value = entries[0].contentRect.width;
    });

    if (timelineContainer.value) {
        resizeObserver.observe(timelineContainer.value);
    }

    measureVehicleNames();
    void document.fonts.ready.then(() => {
        if (timelineBody.value) {
            measureVehicleNames();
        }
    });
});
watch(
    () => props.timeline.rows,
    () => nextTick(measureVehicleNames),
);
watch([viewportWidth, isFullscreen], () => {
    pinch = null;
    pinchOwned = false;
});
onBeforeUnmount(() => {
    rememberTimelinePosition();
    document.removeEventListener('keydown', onTimelineKeydown);
    releaseBodyScroll?.();
    resizeObserver?.disconnect();
});

function toggleFullscreen(): void {
    if (isFullscreen.value) {
        exitFullscreen();

        return;
    }

    isFullscreen.value = true;
}

function exitFullscreen(restoreFocus = false): void {
    if (!isFullscreen.value) {
        return;
    }

    isFullscreen.value = false;

    if (restoreFocus) {
        void nextTick(() => {
            timelineContainer.value
                ?.querySelector<HTMLButtonElement>(
                    '[data-timeline-fullscreen-toggle]',
                )
                ?.focus();
        });
    }
}

function applyFilters(): void {
    visitTimeline();
}

function visitTimeline(): void {
    rangeError.value = validateRange(
        filterState.starts_on,
        filterState.ends_on,
    );

    if (rangeError.value) {
        return;
    }

    clearTimelineSelection();

    router.get('/timeline', queryFor(filterState), {
        preserveScroll: true,
        preserveState: true,
        replace: true,
        onStart: () => (loading.value = true),
        onError: (errors) => {
            rangeError.value =
                typeof errors.ends_on === 'string'
                    ? errors.ends_on
                    : t('The timeline could not be loaded.');
        },
        onFinish: () => (loading.value = false),
    });
}

function resetFilters(): void {
    vehicleNameSearch.value = '';
    vehicleModelFilter.value = '';
    Object.assign(filterState, {
        vehicle_type: '',
        category_id: null,
        vehicle_id: null,
        visibility: 'active',
        status: '',
        available_only: false,
    });
    visitTimeline();
}

function onVehicleTypeChange(): void {
    if (
        filterState.category_id &&
        !filteredCategories.value.some(
            (category) => category.id === filterState.category_id,
        )
    ) {
        filterState.category_id = null;
    }

    if (
        filterState.vehicle_id &&
        !filteredVehicles.value.some(
            (vehicle) => vehicle.id === filterState.vehicle_id,
        )
    ) {
        filterState.vehicle_id = null;
    }
}

function onCategoryChange(): void {
    if (
        filterState.vehicle_id &&
        !filteredVehicles.value.some(
            (vehicle) => vehicle.id === filterState.vehicle_id,
        )
    ) {
        filterState.vehicle_id = null;
    }
}

function onStatusChange(): void {
    if (filterState.status) {
        filterState.available_only = false;
    }
}

function onAvailabilityChange(): void {
    if (filterState.available_only) {
        filterState.status = '';
    }
}

function applyQuickRange(days: TimelineQuickRangeDays): void {
    const range = timelineRangeFromToday(props.timeline.range.today, days);

    if (!range) {
        return;
    }

    filterState.starts_on = range.startsOn;
    filterState.ends_on = range.endsOn;
    visitTimeline();
}

function shiftPeriod(direction: -1 | 1): void {
    const range = shiftTimelineRange(
        filterState.starts_on,
        filterState.ends_on,
        direction,
    );

    if (!range) {
        return;
    }

    filterState.starts_on = range.startsOn;
    filterState.ends_on = range.endsOn;
    visitTimeline();
}

function goToToday(): void {
    // Same window as the default timeline: 90 days from a week before today.
    const range = timelineRangeFromToday(props.timeline.range.today, 90);

    if (!range) {
        return;
    }

    filterState.starts_on = range.startsOn;
    filterState.ends_on = range.endsOn;
    visitTimeline();
}

function isCellFree(row: TimelineVehicle, index: number): boolean {
    return !row.blocked_ranges.some(
        (range) =>
            range.start_index <= index &&
            range.start_index + range.span_days > index,
    );
}

function isRangeFree(
    row: TimelineVehicle,
    startIndex: number,
    endIndex: number,
): boolean {
    if (
        startIndex < 0 ||
        endIndex < startIndex ||
        endIndex >= props.timeline.dates.length
    ) {
        return false;
    }

    for (let index = startIndex; index <= endIndex; index += 1) {
        if (!isCellFree(row, index)) {
            return false;
        }
    }

    return true;
}

function selectTimelineDate(
    row: TimelineVehicle,
    date: string,
    index: number,
): void {
    if (!maintenanceMode.value && (!row.is_active || !isCellFree(row, index))) {
        return;
    }

    const current = rangeSelection.value;

    if (
        !current ||
        current.vehicleId !== row.id ||
        index < current.startIndex
    ) {
        rangeSelection.value = {
            vehicleId: row.id,
            vehicleName: row.name,
            startsOn: date,
            startIndex: index,
        };
        hoveredCell.value = null;
        selectionError.value = '';
        bookingSelection.value = null;

        return;
    }

    if (
        !maintenanceMode.value &&
        !isRangeFree(row, current.startIndex, index)
    ) {
        selectionError.value = t('The selected range includes occupied dates.');

        return;
    }

    bookingSelection.value = {
        vehicleId: row.id,
        vehicleName: row.name,
        startsOn: current.startsOn,
        endsOn: date,
    };
    selectionError.value = '';
    hoveredCell.value = null;

    if (maintenanceMode.value) {
        selectedMaintenance.value = null;
        maintenanceSheetOpen.value = true;
    } else {
        bookingSheetOpen.value = true;
    }
}

function previewTimelineDate(row: TimelineVehicle, index: number): void {
    setHoveredColumn(index);
    const selection = rangeSelection.value;

    if (selection?.vehicleId === row.id && index >= selection.startIndex) {
        hoveredCell.value = { vehicleId: row.id, index };
    }
}

function toggleRowIcons(): void {
    rowIcons.value = !rowIcons.value;
    localStorage.setItem(rowIconsKey, rowIcons.value ? '1' : '0');
}

function clearHoveredCell(vehicleId: number): void {
    setHoveredColumn(null);

    if (hoveredCell.value?.vehicleId === vehicleId) {
        hoveredCell.value = null;
    }
}

function clearTimelineSelection(): void {
    rangeSelection.value = null;
    hoveredCell.value = null;
    bookingSelection.value = null;
    bookingSheetOpen.value = false;
    maintenanceSheetOpen.value = false;
    selectedMaintenance.value = null;
    selectionError.value = '';
}

function handleBookingSheetOpen(open: boolean): void {
    bookingSheetOpen.value = open;

    if (!open) {
        clearTimelineSelection();
    }
}

function toggleMaintenanceMode(): void {
    if (!canManage.value) {
        return;
    }

    clearTimelineSelection();
    maintenanceMode.value = !maintenanceMode.value;
}

function openMaintenance(
    row: TimelineVehicle,
    occupancy: TimelineOccupancy,
): void {
    if (!canManage.value) {
        return;
    }

    bookingSelection.value = {
        vehicleId: row.id,
        vehicleName: row.name,
        startsOn: occupancy.starts_on,
        endsOn: occupancy.ends_on,
    };
    selectedMaintenance.value = occupancy;
    maintenanceSheetOpen.value = true;
}

function onTimelineKeydown(event: KeyboardEvent): void {
    if (
        vehicleInfoOpen.value ||
        maintenanceSheetOpen.value ||
        event.defaultPrevented
    ) {
        return;
    }

    const action = timelineEscapeAction({
        key: event.key,
        fullscreen: isFullscreen.value,
        bookingSheetOpen: bookingSheetOpen.value,
        hasRangeSelection: Boolean(rangeSelection.value),
    });

    if (!action) {
        return;
    }

    if (action === 'exit_fullscreen') {
        event.preventDefault();
        exitFullscreen(true);

        return;
    }

    if (action === 'clear_selection') {
        clearTimelineSelection();
    }
}

function cellSelectionClasses(row: TimelineVehicle, index: number): string[] {
    const preview = selectionPreview.value;

    if (
        !preview ||
        preview.vehicleId !== row.id ||
        index < preview.startIndex ||
        index > preview.endIndex
    ) {
        return [];
    }

    if (!preview.valid) {
        return index === preview.startIndex
            ? [
                  '!bg-amber-100 ring-2 ring-inset ring-amber-500 dark:!bg-amber-950/60',
              ]
            : ['!bg-destructive/15'];
    }

    if (!preview.hasEndCandidate) {
        return [
            '!bg-amber-100 ring-2 ring-inset ring-amber-500 dark:!bg-amber-950/60',
        ];
    }

    return index === preview.startIndex || index === preview.endIndex
        ? [
              '!bg-emerald-200 ring-2 ring-inset ring-emerald-600 dark:!bg-emerald-900/80',
          ]
        : ['!bg-emerald-100 dark:!bg-emerald-950/70'];
}

function isCellSelected(row: TimelineVehicle, index: number): boolean {
    const preview = selectionPreview.value;

    return Boolean(
        preview &&
        preview.vehicleId === row.id &&
        index >= preview.startIndex &&
        index <= preview.endIndex,
    );
}

function cellSelectionLabel(
    row: TimelineVehicle,
    date: string,
    index: number,
): string {
    if (maintenanceMode.value) {
        return t('Select :date for maintenance on :vehicle', {
            date,
            vehicle: row.name,
        });
    }

    const selection = rangeSelection.value;

    const label =
        selection?.vehicleId === row.id && index >= selection.startIndex
            ? t('Select :date as rental end for :vehicle', {
                  date,
                  vehicle: row.name,
              })
            : t('Select :date as rental start for :vehicle', {
                  date,
                  vehicle: row.name,
              });

    return row.partial_day_indices?.includes(index)
        ? `${label}. ${t('Partly occupied. Select actual times to check availability.')}`
        : label;
}

// Booking dates shown inside a bar ("18 Dec – 18 Mar"), when it is wide
// enough to keep the name readable.
const barDateFormat = computed(
    () =>
        new Intl.DateTimeFormat(
            getActiveLocale() === 'ru' ? 'ru-RU' : 'en-GB',
            {
                day: 'numeric',
                month: 'short',
                timeZone: 'UTC',
            },
        ),
);

function occupancyDates(occupancy: TimelineOccupancy): string {
    if (occupancy.span_days * dayWidth.value < 150) {
        return '';
    }

    const start = parseIsoDate(occupancy.starts_on);
    const end = parseIsoDate(occupancy.ends_on);

    return start && end
        ? `${barDateFormat.value.format(start)} – ${barDateFormat.value.format(end)}`
        : '';
}

// A plain click on a booking bar opens the booking over the timeline;
// Ctrl / Cmd / Shift / middle click keep the browser's own link behaviour.
const peekOpen = ref(false);
const peekBookingId = ref<string | null>(null);
const peekMode = ref<'view' | 'edit'>('view');
const peekAction = ref<BookingWindowAction | null>(null);
const peekActionKey = ref(0);

// Right mouse button, or a long press on a phone / iPad, opens quick actions.
const menuOpen = ref(false);
const menuBookingId = ref<string | null>(null);
const menuPoint = ref({ x: 0, y: 0 });
const LONG_PRESS_MS = 500;
let longPressTimer: number | undefined;
let longPressStart: { x: number; y: number } | null = null;
// A long press ends with a click on the bar: that click must not open the window too.
let swallowNextClick = false;

function openBookingMenu(
    event: { clientX: number; clientY: number },
    occupancy: TimelineOccupancy,
): void {
    if (!occupancy.booking_public_id) {
        return;
    }

    menuBookingId.value = occupancy.booking_public_id;
    menuPoint.value = { x: event.clientX, y: event.clientY };
    menuOpen.value = true;
}

function onBookingContextMenu(
    event: MouseEvent,
    occupancy: TimelineOccupancy,
): void {
    if (!occupancy.booking_public_id) {
        return;
    }

    event.preventDefault();
    cancelLongPress();
    openBookingMenu(event, occupancy);
}

function startLongPress(
    event: PointerEvent,
    occupancy: TimelineOccupancy,
): void {
    // A new touch starts fresh, also when iOS sent no click after the last long press.
    swallowNextClick = false;

    if (event.pointerType === 'mouse' || !occupancy.booking_public_id) {
        return;
    }

    cancelLongPress();
    longPressStart = { x: event.clientX, y: event.clientY };
    const point = { clientX: event.clientX, clientY: event.clientY };
    longPressTimer = window.setTimeout(() => {
        longPressTimer = undefined;
        swallowNextClick = true;
        navigator.vibrate?.(10);
        openBookingMenu(point, occupancy);
    }, LONG_PRESS_MS);
}

function moveLongPress(event: PointerEvent): void {
    if (
        longPressStart &&
        Math.hypot(
            event.clientX - longPressStart.x,
            event.clientY - longPressStart.y,
        ) > 10
    ) {
        cancelLongPress();
    }
}

function cancelLongPress(): void {
    window.clearTimeout(longPressTimer);
    longPressTimer = undefined;
    longPressStart = null;
}

function onBookingMenuPick(pick: TimelineBookingMenuPick): void {
    const publicId = menuBookingId.value;

    if (!publicId) {
        return;
    }

    if (pick.kind === 'page') {
        router.visit(bookingHref(publicId));

        return;
    }

    peekBookingId.value = publicId;
    peekMode.value = pick.kind === 'edit' ? 'edit' : 'view';
    peekAction.value = pick.kind === 'edit' ? pick.action : null;
    peekActionKey.value++;
    peekOpen.value = true;
}

watch(peekOpen, (open) => {
    if (!open) {
        peekMode.value = 'view';
        peekAction.value = null;
    }
});

function openBookingPeek(
    event: MouseEvent,
    occupancy: TimelineOccupancy,
): void {
    if (swallowNextClick) {
        swallowNextClick = false;
        event.preventDefault();

        return;
    }

    if (
        !occupancy.booking_public_id ||
        event.button !== 0 ||
        event.ctrlKey ||
        event.metaKey ||
        event.shiftKey ||
        event.altKey
    ) {
        return;
    }

    event.preventDefault();
    peekBookingId.value = occupancy.booking_public_id;
    peekMode.value = 'view';
    peekAction.value = null;
    peekOpen.value = true;
}

function bookingHref(publicId: string): string {
    const params = new URLSearchParams({
        return_to: appliedTimelineHref.value,
    });

    return `/bookings/${publicId}?${params}`;
}

function occupancyStyle(
    occupancy: TimelineOccupancy & TimelineOccupancyPlacement,
): Record<string, string> {
    const geometry = timelineBookingGeometry(
        vehicleColumnWidth.value,
        dayWidth.value,
        occupancy.display_start_index,
        occupancy.display_span_days,
        zoom.value,
    );
    const layout = timelineOccupancyLayout(
        zoom.value,
        unref(display).compact,
        occupancy.lane,
        occupancy.status === 'completed',
    );

    const statusColor = statusColors.value?.[occupancy.status];
    // Dark design styles tint each finished booking with a hue of its own.
    const barColor =
        statusColor &&
        adminStyle.value !== 'classic' &&
        occupancy.status === 'completed'
            ? timelineHistoryColor(statusColor, occupancy.id)
            : statusColor;

    return {
        ...timelineColorStyle(barColor),
        // Glow colour of the bar in the dark admin design styles.
        '--admin-glow': barColor ?? '',
        top: `${layout.top}px`,
        height: `${layout.height}px`,
        left: `${geometry.left}px`,
        width: `${geometry.width}px`,
        // A shared-day segment can be narrower than the normal padding.
        paddingInline: `${Math.max(0, Math.min(8 * zoom.value, (geometry.width - 2) / 2))}px`,
    };
}

function occupancyClass(occupancy: TimelineOccupancy): string[] {
    return [
        timelineStatusClasses[occupancy.status],
        occupancy.continues_before ? 'rounded-l-none border-l-0' : '',
        occupancy.continues_after ? 'rounded-r-none border-r-0' : '',
    ];
}

function occupancyTitle(occupancy: TimelineOccupancy): string {
    return timelineEntryTitle(occupancy, t, formatRange, formatDateTime);
}

function vehicleDetails(row: TimelineVehicle): string {
    return [
        t(row.type),
        row.category?.name,
        row.inventory_code,
        !row.is_active ? t('inactive') : !row.is_visible ? t('internal') : null,
    ]
        .filter((part): part is string => Boolean(part))
        .join(' · ');
}

function rowStyle(row: TimelineVehicle): Record<string, string> {
    return {
        minHeight: `${timelineRowHeight(
            zoom.value,
            unref(display).compact,
            occupancyLanes(row.occupancies, props.timeline.range.starts_on),
        )}px`,
        width: `${gridWidth.value}px`,
        '--bike-color': vehicleRowColor(row.id),
        '--paint-color':
            vehicleNameParts(row.name).ink ?? vehicleRowColor(row.id),
    };
}

function timelineHref(filters: TimelineFilters): string {
    return `/timeline?${new URLSearchParams(queryFor(filters))}`;
}

function queryFor(filters: TimelineFilters): Record<string, string> {
    const query: Record<string, string> = {
        starts_on: filters.starts_on,
        ends_on: filters.ends_on,
    };

    if (filters.vehicle_type) {
        query.vehicle_type = filters.vehicle_type;
    }

    if (filters.category_id) {
        query.category_id = String(filters.category_id);
    }

    if (filters.vehicle_id) {
        query.vehicle_id = String(filters.vehicle_id);
    }

    if (filters.visibility && filters.visibility !== 'active') {
        query.visibility = filters.visibility;
    }

    if (filters.status) {
        query.status = filters.status;
    }

    if (filters.available_only) {
        query.available_only = '1';
    }

    return query;
}

function validateRange(startsOn: string, endsOn: string): string {
    const start = parseIsoDate(startsOn);
    const end = parseIsoDate(endsOn);

    if (!start || !end) {
        return t('Select both dates.');
    }

    if (end < start) {
        return t('End date must be on or after the start date.');
    }

    if (inclusiveDays(start, end) > 186) {
        return t('The timeline range cannot exceed 186 days.');
    }

    return '';
}

function parseIsoDate(value: string): Date | null {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) {
        return null;
    }

    const [year, month, day] = value.split('-').map(Number);
    const date = new Date(Date.UTC(year, month - 1, day));

    return toIsoDate(date) === value ? date : null;
}

function toIsoDate(value: Date): string {
    return value.toISOString().slice(0, 10);
}

function inclusiveDays(start: Date, end: Date): number {
    return Math.floor((end.getTime() - start.getTime()) / 86_400_000) + 1;
}

function formatRange(startsOn: string, endsOn: string): string {
    const start = parseIsoDate(startsOn);
    const end = parseIsoDate(endsOn);

    if (!start || !end) {
        return `${startsOn} - ${endsOn}`;
    }

    const formatter = new Intl.DateTimeFormat(
        getActiveLocale() === 'ru' ? 'ru-RU' : 'en-GB',
        {
            day: '2-digit',
            month: 'short',
            year: 'numeric',
            timeZone: 'UTC',
        },
    );

    return `${formatter.format(start)} - ${formatter.format(end)}`;
}
</script>

<template>
    <Head :title="t('Availability timeline')" />

    <!--
        Bike icon cut-out: the icons sit on a flat navy square (20,25,35).
        Bright pixels and neutral (not navy) pixels stay, so black bikes stay
        solid; the navy background goes. A thin white outline is drawn around
        what is left.
    -->
    <svg
        width="0"
        height="0"
        class="absolute"
        aria-hidden="true"
        focusable="false"
    >
        <filter
            id="timeline-icon-cutout"
            color-interpolation-filters="sRGB"
            x="-10%"
            y="-10%"
            width="120%"
            height="120%"
        >
            <feColorMatrix
                in="SourceGraphic"
                type="matrix"
                values="0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 2 3 1 0 -0.85"
                result="bright"
            />
            <feColorMatrix
                in="SourceGraphic"
                type="matrix"
                values="0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 40 0 -40 0 1.8"
                result="neutral"
            />
            <feComposite
                in="bright"
                in2="neutral"
                operator="arithmetic"
                k2="1"
                k3="1"
                result="keep"
            />
            <feComposite
                in="SourceGraphic"
                in2="keep"
                operator="in"
                result="bike"
            />
            <feMorphology
                in="bike"
                operator="dilate"
                radius="1.3"
                result="wide"
            />
            <feFlood flood-color="#ffffff" />
            <feComposite in2="wide" operator="in" result="outline" />
            <feMerge>
                <feMergeNode in="outline" />
                <feMergeNode in="bike" />
            </feMerge>
        </filter>
    </svg>

    <div
        ref="timelineContainer"
        class="timeline-page flex min-w-0 flex-1 flex-col bg-background transition-colors duration-[350ms] motion-reduce:transition-none"
        :class="
            isFullscreen
                ? 'fixed inset-0 z-40 h-dvh min-h-0 w-screen overflow-hidden'
                : ''
        "
        :data-fullscreen="isFullscreen ? 'true' : undefined"
    >
        <!-- Top menu: title, schedule settings and filters. It uses the panel
             font, like other admin pages; only the grid uses the timeline font. -->
        <div v-if="!isFullscreen" class="timeline-toolbar">
            <header
                v-if="!isFullscreen"
                class="flex flex-col gap-4 border-b px-4 py-5 sm:flex-row sm:items-center sm:justify-between sm:px-6 lg:px-8"
            >
                <div class="min-w-0">
                    <p class="text-sm text-muted-foreground">
                        {{ t('Fleet availability') }}
                    </p>
                    <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                        <h1 class="text-2xl font-semibold">
                            {{ t('Timeline') }}
                        </h1>
                        <span
                            class="text-sm text-muted-foreground tabular-nums"
                            >{{ rangeLabel }}</span
                        >
                    </div>
                </div>
                <div class="flex items-center gap-2 self-end sm:self-auto">
                    <Button v-if="canManage" variant="outline" as-child>
                        <Link
                            href="/settings/appearance#timeline-colors"
                            data-timeline-colors-link
                        >
                            <Palette />{{ t('Timeline colors') }}
                        </Link>
                    </Button>
                    <Button as-child>
                        <Link :href="newBookingHref"
                            ><Plus />{{ t('New booking') }}</Link
                        >
                    </Button>
                    <Tooltip v-if="timeline.rows.length === 0">
                        <TooltipTrigger as-child>
                            <Button
                                type="button"
                                variant="outline"
                                size="icon"
                                data-timeline-fullscreen-toggle
                                aria-keyshortcuts="Escape"
                                :aria-label="
                                    t(
                                        isFullscreen
                                            ? 'Collapse calendar'
                                            : 'Expand calendar',
                                    )
                                "
                                :aria-pressed="isFullscreen"
                                :title="
                                    t(
                                        isFullscreen
                                            ? 'Collapse calendar'
                                            : 'Expand calendar',
                                    )
                                "
                                @click="toggleFullscreen"
                            >
                                <Expand />
                            </Button>
                        </TooltipTrigger>
                        <TooltipContent>
                            {{
                                t(
                                    isFullscreen
                                        ? 'Collapse calendar'
                                        : 'Expand calendar',
                                )
                            }}
                        </TooltipContent>
                    </Tooltip>
                </div>
            </header>

            <section
                v-if="!isFullscreen"
                class="border-b px-4 py-4 sm:px-6 lg:px-8"
            >
                <div class="mb-3 flex items-center justify-between gap-3">
                    <h2 class="text-sm font-semibold">
                        {{ t('Schedule settings') }}
                    </h2>
                    <Button
                        variant="outline"
                        size="sm"
                        :aria-expanded="display.filtersOpen"
                        aria-controls="timeline-filter-panel"
                        @click="display.filtersOpen = !display.filtersOpen"
                    >
                        {{
                            t(
                                display.filtersOpen
                                    ? 'Collapse filters'
                                    : 'Expand filters',
                            )
                        }}
                        <ChevronDown
                            class="transition-transform duration-[350ms] motion-reduce:transition-none"
                            :class="display.filtersOpen ? 'rotate-180' : ''"
                        />
                    </Button>
                </div>
                <div
                    class="timeline-collapse"
                    :class="{ 'is-collapsed': !display.filtersOpen }"
                    :inert="!display.filtersOpen"
                >
                    <div
                        id="timeline-filter-panel"
                        class="min-h-0 overflow-hidden"
                    >
                        <div
                            class="flex flex-col gap-3 xl:flex-row xl:items-end"
                        >
                            <div class="flex items-center gap-1">
                                <Button
                                    variant="outline"
                                    size="icon"
                                    :title="t('Previous period')"
                                    :disabled="loading"
                                    @click="shiftPeriod(-1)"
                                >
                                    <ChevronLeft />
                                    <span class="sr-only">{{
                                        t('Previous period')
                                    }}</span>
                                </Button>
                                <Button
                                    variant="outline"
                                    :disabled="loading"
                                    @click="goToToday"
                                >
                                    <CalendarDays />{{ t('Today') }}
                                </Button>
                                <Button
                                    variant="outline"
                                    size="icon"
                                    :title="t('Next period')"
                                    :disabled="loading"
                                    @click="shiftPeriod(1)"
                                >
                                    <ChevronRight />
                                    <span class="sr-only">{{
                                        t('Next period')
                                    }}</span>
                                </Button>
                            </div>

                            <div
                                class="flex flex-wrap items-center gap-1.5"
                                role="group"
                                :aria-label="t('Calendar range')"
                            >
                                <Button
                                    v-for="days in timelineQuickRangeDays"
                                    :key="days"
                                    variant="outline"
                                    :class="
                                        activeQuickRangeDays === days
                                            ? 'timeline-range-active'
                                            : ''
                                    "
                                    :aria-pressed="
                                        activeQuickRangeDays === days
                                    "
                                    :disabled="loading"
                                    @click="applyQuickRange(days)"
                                    >{{
                                        t(':count days', { count: days })
                                    }}</Button
                                >
                            </div>
                            <Button
                                variant="ghost"
                                :aria-expanded="display.customRange"
                                @click="
                                    display.customRange = !display.customRange
                                "
                                >{{ t('Other period') }}</Button
                            >
                        </div>
                        <form
                            v-if="display.customRange"
                            class="flex flex-1 flex-col gap-3 sm:flex-row sm:items-end"
                            @submit.prevent="applyFilters"
                        >
                            <div class="w-full sm:max-w-44">
                                <Label for="timeline_starts_on">{{
                                    t('From')
                                }}</Label>
                                <AdminDateInput
                                    id="timeline_starts_on"
                                    v-model="filterState.starts_on"
                                    class="mt-1.5"
                                />
                            </div>
                            <div class="w-full sm:max-w-44">
                                <Label for="timeline_ends_on">{{
                                    t('To')
                                }}</Label>
                                <AdminDateInput
                                    id="timeline_ends_on"
                                    v-model="filterState.ends_on"
                                    class="mt-1.5"
                                />
                            </div>
                            <Button type="submit" :disabled="loading">{{
                                t('Apply')
                            }}</Button>
                            <p
                                v-if="rangeError"
                                class="pb-2 text-sm text-destructive"
                                role="alert"
                            >
                                {{ rangeError }}
                            </p>
                        </form>

                        <form
                            class="mt-4 grid gap-3 border-t pt-4 sm:grid-cols-2 lg:grid-cols-4 2xl:grid-cols-[repeat(5,minmax(0,1fr))_auto_auto]"
                            @submit.prevent="applyFilters"
                        >
                            <div>
                                <Label for="timeline_type">{{
                                    t('Type')
                                }}</Label>
                                <AdminSelect
                                    id="timeline_type"
                                    v-model="filterState.vehicle_type"
                                    class="mt-1.5"
                                    :options="[
                                        { value: '', label: t('All types') },
                                        ...options.vehicle_types.map(
                                            (type) => ({
                                                value: type,
                                                label: t(type),
                                            }),
                                        ),
                                    ]"
                                    @change="onVehicleTypeChange"
                                />
                            </div>
                            <div>
                                <Label for="timeline_category">{{
                                    t('Category')
                                }}</Label>
                                <AdminSelect
                                    id="timeline_category"
                                    v-model="filterState.category_id"
                                    class="mt-1.5"
                                    :options="[
                                        {
                                            value: null,
                                            label: t('All categories'),
                                        },
                                        ...filteredCategories.map(
                                            (category) => ({
                                                value: category.id,
                                                label: category.name,
                                            }),
                                        ),
                                    ]"
                                    @change="onCategoryChange"
                                />
                            </div>
                            <div>
                                <Label for="timeline_vehicle">{{
                                    t('Vehicle')
                                }}</Label>
                                <AdminSelect
                                    id="timeline_vehicle"
                                    v-model="filterState.vehicle_id"
                                    class="mt-1.5"
                                    :options="[
                                        {
                                            value: null,
                                            label: t('All vehicles'),
                                        },
                                        ...filteredVehicles.map((vehicle) => ({
                                            value: vehicle.id,
                                            label: vehicle.name,
                                        })),
                                    ]"
                                />
                            </div>
                            <div>
                                <Label for="timeline_visibility">{{
                                    t('Visibility')
                                }}</Label>
                                <AdminSelect
                                    id="timeline_visibility"
                                    v-model="filterState.visibility"
                                    class="mt-1.5"
                                    :options="[
                                        {
                                            value: 'active',
                                            label: t('All active'),
                                        },
                                        {
                                            value: 'visible',
                                            label: t('Client-visible'),
                                        },
                                        {
                                            value: 'hidden',
                                            label: t('Internal only'),
                                        },
                                        {
                                            value: 'inactive',
                                            label: t('Inactive'),
                                        },
                                        {
                                            value: 'all',
                                            label: t('All records'),
                                        },
                                    ]"
                                />
                            </div>
                            <div>
                                <Label for="timeline_status">{{
                                    t('Bookings and availability')
                                }}</Label>
                                <AdminSelect
                                    id="timeline_status"
                                    v-model="filterState.status"
                                    class="mt-1.5"
                                    :options="[
                                        {
                                            value: '',
                                            label: t('All bookings and blocks'),
                                        },
                                        ...options.statuses.map((status) => ({
                                            value: status,
                                            label: t(
                                                timelineStatusLabels[status],
                                            ),
                                        })),
                                    ]"
                                    @change="onStatusChange"
                                />
                            </div>
                            <label
                                class="flex h-9 cursor-pointer items-center gap-2 self-end rounded-md border px-3 text-sm whitespace-nowrap"
                            >
                                <input
                                    v-model="filterState.available_only"
                                    type="checkbox"
                                    class="size-4 accent-foreground"
                                    @change="onAvailabilityChange"
                                />
                                {{ t('Available only') }}
                            </label>
                            <div
                                class="flex flex-wrap items-end gap-2 sm:col-span-full lg:col-span-1 lg:gap-1"
                            >
                                <Button
                                    type="submit"
                                    variant="secondary"
                                    :disabled="loading"
                                    >{{ t('Filter') }}</Button
                                >
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    :title="t('Reset filters')"
                                    :disabled="loading"
                                    @click="resetFilters"
                                >
                                    <FilterX />
                                    <span class="sr-only">{{
                                        t('Reset filters')
                                    }}</span>
                                </Button>
                                <input
                                    id="timeline_vehicle_search_mobile"
                                    v-model="vehicleNameSearch"
                                    type="search"
                                    class="h-9 min-w-0 flex-1 basis-28 rounded-md border bg-background px-3 text-sm lg:hidden"
                                    :placeholder="t('Search by name or model')"
                                    :aria-label="t('Search by name')"
                                    @keydown.enter.prevent
                                />
                                <AdminSelect
                                    id="timeline_model_filter_mobile"
                                    v-model="vehicleModelFilter"
                                    :aria-label="t('Model')"
                                    class="w-32 shrink-0 lg:hidden"
                                    :options="vehicleModelOptions"
                                />
                            </div>
                        </form>
                    </div>
                </div>
            </section>

            <section
                v-if="!isFullscreen"
                class="flex flex-wrap items-center gap-x-4 gap-y-3 border-b px-4 py-3 text-sm sm:px-6 lg:px-8"
            >
                <div
                    class="flex w-full flex-wrap gap-x-5 gap-y-1 tabular-nums lg:w-auto"
                >
                    <span>{{
                        t('Vehicles count', { count: visibleStats.vehicles })
                    }}</span>
                    <span class="text-emerald-700 dark:text-emerald-400">{{
                        t('Fully free count', { count: visibleStats.available })
                    }}</span>
                    <span class="text-muted-foreground">{{
                        t('Blocks count', { count: visibleStats.occupancies })
                    }}</span>
                </div>
                <div
                    class="hidden items-center gap-2 lg:flex lg:flex-[1_1_24rem]"
                >
                    <label class="sr-only" for="timeline_vehicle_search">{{
                        t('Search by name')
                    }}</label>
                    <input
                        id="timeline_vehicle_search"
                        v-model="vehicleNameSearch"
                        type="search"
                        class="h-9 max-w-60 min-w-44 flex-1 rounded-md border bg-background px-3 text-sm"
                        :placeholder="t('Search by name or model')"
                    />
                    <label class="sr-only" for="timeline_model_filter">{{
                        t('Model')
                    }}</label>
                    <AdminSelect
                        id="timeline_model_filter"
                        v-model="vehicleModelFilter"
                        class="w-44 flex-none"
                        :options="vehicleModelOptions"
                    />
                </div>
                <div
                    class="flex w-full flex-wrap items-center gap-x-4 gap-y-1 lg:w-auto"
                >
                    <span
                        v-for="status in options.statuses"
                        :key="status"
                        class="flex items-center gap-1.5 text-xs text-muted-foreground"
                    >
                        <span
                            class="size-2.5 rounded-full border"
                            :class="timelineStatusClasses[status]"
                            :style="timelineColorStyle(statusColors?.[status])"
                            :data-timeline-legend-status="status"
                        />
                        {{ t(timelineStatusLabels[status]) }}
                    </span>
                </div>
                <p
                    class="w-full text-xs text-muted-foreground"
                    data-timeline-history-note
                >
                    {{
                        t(
                            'To book dates under a completed rental, select the free cells below its bar.',
                        )
                    }}
                </p>
            </section>
            <section
                v-if="!isFullscreen && rangeSelection"
                class="border-b border-amber-300 bg-amber-50 px-4 py-3 text-amber-950 sm:px-6 lg:px-8 dark:border-amber-800 dark:bg-amber-950/35 dark:text-amber-100"
                aria-live="polite"
            >
                <div class="flex items-start justify-between gap-4">
                    <div class="flex min-w-0 gap-3">
                        <CalendarDays class="mt-0.5 size-4 shrink-0" />
                        <div class="min-w-0">
                            <p class="text-sm font-semibold">
                                {{
                                    t('Start selected: :vehicle, :date', {
                                        vehicle: rangeSelection.vehicleName,
                                        date: rangeSelection.startsOn,
                                    })
                                }}
                            </p>
                            <p
                                class="mt-0.5 text-xs text-amber-800 dark:text-amber-200"
                            >
                                {{
                                    t(
                                        maintenanceMode
                                            ? 'Choose the maintenance end date in the same row.'
                                            : 'Choose the rental end date in the same row.',
                                    )
                                }}
                            </p>
                            <p
                                v-if="selectionError"
                                class="mt-1 text-sm font-medium text-destructive"
                                role="alert"
                            >
                                {{ selectionError }}
                            </p>
                        </div>
                    </div>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        class="shrink-0"
                        @click="clearTimelineSelection"
                    >
                        <X />{{ t('Cancel selection') }}
                    </Button>
                </div>
            </section>
        </div>

        <section
            class="timeline-grid-panel relative min-h-0 min-w-0 flex-1"
            :style="
                isFullscreen
                    ? { display: 'flex', flexDirection: 'column' }
                    : undefined
            "
            :class="isFullscreen ? 'h-dvh' : ''"
            :aria-label="t('Vehicle availability')"
        >
            <div class="flex flex-wrap items-center gap-3 border-b px-4 py-3">
                <Button
                    v-if="canManage"
                    type="button"
                    :variant="maintenanceMode ? 'default' : 'outline'"
                    :aria-pressed="maintenanceMode"
                    data-maintenance-mode
                    @click="toggleMaintenanceMode"
                    >{{ t('Mark maintenance or breakdown') }}</Button
                >
                <p
                    v-if="maintenanceMode"
                    role="status"
                    class="text-sm text-muted-foreground"
                >
                    {{
                        t(
                            'Select the first and last day in the vehicle row, including occupied days. For one day, select it twice.',
                        )
                    }}
                </p>
            </div>
            <Button
                v-if="isFullscreen && timeline.rows.length === 0"
                type="button"
                variant="secondary"
                size="icon"
                class="absolute top-2 right-2 z-50"
                data-timeline-fullscreen-toggle
                :aria-label="t('Collapse calendar')"
                aria-keyshortcuts="Escape"
                @click="exitFullscreen(true)"
                ><Minimize
            /></Button>
            <div
                v-if="timeline.rows.length === 0"
                class="flex h-full min-h-80 flex-col items-center justify-center px-6 text-center"
            >
                <FilterX class="mb-3 size-8 text-muted-foreground" />
                <h2 class="font-medium">
                    {{ t('No vehicles match these filters') }}
                </h2>
                <Button
                    v-if="!isFullscreen"
                    variant="outline"
                    class="mt-4"
                    @click="resetFilters"
                >
                    {{ t('Reset filters') }}
                </Button>
            </div>

            <div
                v-if="timeline.rows.length > 0"
                ref="timelineHead"
                class="timeline-grid-font sticky top-0 z-30 shrink-0 overflow-x-auto bg-background"
                @scroll="syncHorizontal($event, timelineBody)"
                :style="zoomStyles"
            >
                <div
                    class="timeline-grid-head flex h-24 border-b bg-background shadow-xs"
                    :style="{
                        width: `${gridWidth}px`,
                        height: `${vehicleHeaderHeight}px`,
                    }"
                >
                    <div
                        class="timeline-vehicle-head sticky left-0 z-40 flex min-w-0 shrink-0 flex-col justify-between border-r bg-background text-xs font-semibold text-muted-foreground"
                        :style="{
                            width: `${vehicleColumnWidth}px`,
                            height: `${vehicleHeaderHeight}px`,
                            fontSize: `${12 * zoom}px`,
                            paddingInline: `${8 * zoom}px`,
                            paddingBlock: `${6 * zoom}px`,
                        }"
                    >
                        <div
                            class="flex items-center justify-between"
                            :class="
                                narrowVehicleColumn
                                    ? 'timeline-compact-header-controls'
                                    : ''
                            "
                            :style="{ gap: `${4 * zoom}px` }"
                        >
                            <div
                                class="flex items-center"
                                :class="
                                    narrowVehicleColumn
                                        ? 'timeline-compact-period-grid'
                                        : ''
                                "
                                :style="{
                                    gap: `${(narrowVehicleColumn ? 2 : 4) * zoom}px`,
                                }"
                                role="group"
                                :aria-label="t('Calendar range')"
                            >
                                <Button
                                    v-for="days in timelineHeaderRangeDays"
                                    :key="days"
                                    type="button"
                                    variant="outline"
                                    :style="{
                                        width: `${(narrowVehicleColumn ? 30 : 40) * zoom}px`,
                                        height: `${(narrowVehicleColumn ? 24 : 32) * zoom}px`,
                                        minWidth: `${(narrowVehicleColumn ? 30 : 40) * zoom}px`,
                                        paddingInline: `${4 * zoom}px`,
                                        paddingBlock: `${(narrowVehicleColumn ? 2 : 4) * zoom}px`,
                                        fontSize: `${(narrowVehicleColumn ? 10 : 12) * zoom}px`,
                                    }"
                                    :class="
                                        activeQuickRangeDays === days
                                            ? 'timeline-range-active'
                                            : ''
                                    "
                                    :disabled="loading"
                                    :aria-pressed="
                                        activeQuickRangeDays === days
                                    "
                                    :aria-label="
                                        t('Show :count days', {
                                            count: days,
                                        })
                                    "
                                    :title="
                                        t('Show :count days', {
                                            count: days,
                                        })
                                    "
                                    @click="applyQuickRange(days)"
                                    >{{ days }}</Button
                                >
                            </div>
                            <Button
                                type="button"
                                variant="outline"
                                size="icon"
                                :class="
                                    narrowVehicleColumn
                                        ? 'timeline-compact-fullscreen'
                                        : ''
                                "
                                :style="{
                                    width: `${(narrowVehicleColumn ? 24 : 28) * zoom}px`,
                                    height: `${(narrowVehicleColumn ? 24 : 28) * zoom}px`,
                                }"
                                data-timeline-fullscreen-toggle
                                aria-keyshortcuts="Escape"
                                :aria-label="
                                    t(
                                        isFullscreen
                                            ? 'Collapse calendar'
                                            : 'Expand calendar',
                                    )
                                "
                                :aria-pressed="isFullscreen"
                                :title="
                                    t(
                                        isFullscreen
                                            ? 'Collapse calendar'
                                            : 'Expand calendar',
                                    )
                                "
                                @click="toggleFullscreen"
                            >
                                <Minimize
                                    v-if="isFullscreen"
                                    :style="{
                                        width: `${12 * zoom}px`,
                                        height: `${12 * zoom}px`,
                                    }"
                                />
                                <Expand
                                    v-else
                                    :style="{
                                        width: `${12 * zoom}px`,
                                        height: `${12 * zoom}px`,
                                    }"
                                />
                            </Button>
                        </div>
                        <div
                            class="flex items-center justify-between"
                            :class="
                                narrowVehicleColumn
                                    ? 'timeline-compact-tool-grid'
                                    : ''
                            "
                            :style="{ gap: `${6 * zoom}px` }"
                        >
                            <span
                                v-if="!narrowVehicleColumn && zoom >= 1"
                                class="shrink-0"
                                >{{ t('Vehicle') }}</span
                            >
                            <div
                                class="flex items-center"
                                :class="
                                    narrowVehicleColumn
                                        ? 'timeline-compact-zoom'
                                        : ''
                                "
                                :style="{ gap: `${3 * zoom}px` }"
                                role="group"
                                :aria-label="t('Timeline zoom')"
                            >
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="icon"
                                    :style="{
                                        width: `${(narrowVehicleColumn ? 26 : 32) * zoom}px`,
                                        height: `${(narrowVehicleColumn ? 26 : 32) * zoom}px`,
                                    }"
                                    :disabled="zoom <= timelineZoomLimits.min"
                                    :aria-label="t('Zoom out')"
                                    :title="t('Zoom out')"
                                    @click="changeZoom(-1)"
                                    ><Minus
                                        :style="{
                                            width: `${14 * zoom}px`,
                                            height: `${14 * zoom}px`,
                                        }"
                                /></Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    class="text-xs tabular-nums"
                                    :style="{
                                        height: `${(narrowVehicleColumn ? 26 : 32) * zoom}px`,
                                        minWidth: `${(narrowVehicleColumn ? 34 : 40) * zoom}px`,
                                        paddingInline: `${4 * zoom}px`,
                                        paddingBlock: `${4 * zoom}px`,
                                        fontSize: `${(narrowVehicleColumn ? 11 : 12) * zoom}px`,
                                    }"
                                    :aria-label="t('Reset zoom')"
                                    :title="`${zoomPercent}% (50–150%)`"
                                    @click="changeZoom(0)"
                                    ><span aria-live="polite"
                                        >{{ zoomPercent }}%</span
                                    ></Button
                                >
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="icon"
                                    :style="{
                                        width: `${(narrowVehicleColumn ? 26 : 32) * zoom}px`,
                                        height: `${(narrowVehicleColumn ? 26 : 32) * zoom}px`,
                                    }"
                                    :disabled="zoom >= timelineZoomLimits.max"
                                    :aria-label="t('Zoom in')"
                                    :title="t('Zoom in')"
                                    @click="changeZoom(1)"
                                    ><Plus
                                        :style="{
                                            width: `${14 * zoom}px`,
                                            height: `${14 * zoom}px`,
                                        }"
                                /></Button>
                            </div>
                            <Button
                                type="button"
                                variant="outline"
                                size="icon"
                                :class="
                                    narrowVehicleColumn
                                        ? 'timeline-compact-icons'
                                        : ''
                                "
                                :style="{
                                    width: `${(narrowVehicleColumn ? 24 : 28) * zoom}px`,
                                    height: `${(narrowVehicleColumn ? 24 : 28) * zoom}px`,
                                }"
                                :aria-pressed="rowIcons"
                                :aria-label="
                                    t(
                                        rowIcons
                                            ? 'Hide bike icons'
                                            : 'Show bike icons',
                                    )
                                "
                                :title="
                                    t(
                                        rowIcons
                                            ? 'Hide bike icons'
                                            : 'Show bike icons',
                                    )
                                "
                                data-timeline-icons-toggle
                                @click="toggleRowIcons"
                            >
                                <ImageIcon
                                    v-if="rowIcons"
                                    :style="{
                                        width: `${14 * zoom}px`,
                                        height: `${14 * zoom}px`,
                                    }"
                                />
                                <ImageOff
                                    v-else
                                    :style="{
                                        width: `${14 * zoom}px`,
                                        height: `${14 * zoom}px`,
                                    }"
                                />
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                size="icon"
                                :class="
                                    narrowVehicleColumn
                                        ? 'timeline-compact-toggle'
                                        : ''
                                "
                                :style="{
                                    width: `${(narrowVehicleColumn ? 24 : 28) * zoom}px`,
                                    height: `${(narrowVehicleColumn ? 24 : 28) * zoom}px`,
                                }"
                                :aria-pressed="narrowVehicleColumn"
                                :aria-label="
                                    t(
                                        narrowVehicleColumn
                                            ? 'Restore vehicle column width'
                                            : 'Compact vehicle column',
                                    )
                                "
                                :title="
                                    t(
                                        narrowVehicleColumn
                                            ? 'Restore vehicle column width'
                                            : 'Compact vehicle column',
                                    )
                                "
                                @click="
                                    narrowVehicleColumn = !narrowVehicleColumn
                                "
                            >
                                <ArrowLeftRight
                                    :style="{
                                        width: `${14 * zoom}px`,
                                        height: `${14 * zoom}px`,
                                    }"
                                />
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                size="icon"
                                :class="
                                    narrowVehicleColumn
                                        ? 'timeline-compact-details'
                                        : ''
                                "
                                :style="{
                                    width: `${(narrowVehicleColumn ? 24 : 28) * zoom}px`,
                                    height: `${(narrowVehicleColumn ? 24 : 28) * zoom}px`,
                                }"
                                :aria-expanded="!display.compact"
                                :aria-label="
                                    t(
                                        display.compact
                                            ? 'Show vehicle details'
                                            : 'Hide vehicle details',
                                    )
                                "
                                :title="
                                    t(
                                        display.compact
                                            ? 'Show vehicle details'
                                            : 'Hide vehicle details',
                                    )
                                "
                                @click="display.compact = !display.compact"
                            >
                                <ChevronDown
                                    :class="
                                        !display.compact ? 'rotate-180' : ''
                                    "
                                    :style="{
                                        width: `${14 * zoom}px`,
                                        height: `${14 * zoom}px`,
                                    }"
                                />
                            </Button>
                        </div>
                    </div>
                    <div
                        class="relative flex"
                        :style="{
                            height: `${vehicleHeaderHeight}px`,
                            paddingTop: `${vehicleHeaderHeight / 2}px`,
                        }"
                    >
                        <div
                            class="absolute inset-x-0 top-0 flex"
                            :style="{ height: `${vehicleHeaderHeight / 2}px` }"
                        >
                            <div
                                v-for="(band, bandIndex) in monthBands"
                                :key="band.start"
                                class="timeline-month flex shrink-0 items-center justify-center border-r text-xs font-extrabold tracking-widest uppercase"
                                :data-month-band="band.month"
                                :class="{
                                    'timeline-month-change':
                                        bandIndex > 0 &&
                                        monthBands[bandIndex - 1].month !==
                                            band.month,
                                }"
                                @mouseenter="setHoveredMonth(band.month)"
                                @mouseleave="setHoveredMonth(null)"
                                :style="{
                                    width: `${band.span * dayWidth}px`,
                                }"
                            >
                                <!-- A short piece of a week shows the first letters, a single day none. -->
                                <span
                                    class="timeline-month-label truncate px-3"
                                    :title="band.label"
                                    >{{
                                        band.span * dayWidth < 60
                                            ? ''
                                            : band.span * dayWidth < 110
                                              ? band.label.slice(0, 3)
                                              : band.label
                                    }}</span
                                >
                            </div>
                        </div>
                        <div
                            v-for="(date, index) in localizedDates"
                            :key="date.date"
                            class="timeline-date-head flex shrink-0 flex-col items-center justify-center border-r text-xs tabular-nums"
                            :data-day-index="index"
                            @mouseenter="setHoveredColumn(index)"
                            @mouseleave="setHoveredColumn(null)"
                            :class="[
                                date.is_weekend ? 'timeline-weekend-head' : '',
                                date.date.endsWith('-01') && index > 0
                                    ? 'timeline-month-start'
                                    : '',
                                weekStarts.has(index)
                                    ? 'timeline-week-start'
                                    : '',
                                date.is_today
                                    ? 'bg-cyan-50 text-cyan-900 dark:bg-cyan-950 dark:text-cyan-100'
                                    : '',
                            ]"
                            :style="{ width: `${dayWidth}px` }"
                            :title="date.date"
                        >
                            <strong>{{ date.day }}</strong>
                            <span
                                class="text-[10px] text-muted-foreground uppercase"
                                :class="[
                                    date.weekdayIndex === 6
                                        ? 'timeline-saturday-label'
                                        : '',
                                    date.weekdayIndex === 0
                                        ? 'timeline-sunday-label'
                                        : '',
                                ]"
                                >{{ date.weekday.slice(0, 2) }}</span
                            >
                        </div>
                    </div>
                </div>
            </div>
            <div
                v-if="timeline.rows.length > 0"
                ref="timelineBody"
                @scroll="syncHorizontal($event, timelineHead)"
                @pointerdown.capture="startPointerGesture"
                @pointermove.capture="movePointerGesture"
                @pointerup.capture="endPointerGesture"
                @pointercancel.capture="endPointerGesture"
                @touchstart.capture="startTimelineTouch"
                @touchmove.capture="moveTimelineTouch"
                @touchend.capture="endTimelineTouch"
                @touchcancel.capture="endTimelineTouch"
                @click.capture="guardGestureClick"
                :style="zoomStyles"
                class="timeline-scroll-area timeline-grid-font max-w-full overflow-auto overscroll-x-contain overscroll-y-auto [contain:paint]"
                :class="[
                    isFullscreen
                        ? 'max-h-none min-h-0 flex-1'
                        : 'min-h-[360px]',
                    loading ? 'opacity-60' : '',
                ]"
                :aria-busy="loading"
            >
                <div class="relative" :style="{ width: `${gridWidth}px` }">
                    <div
                        v-if="visibleTimelineRows.length === 0"
                        class="flex min-h-32 items-center text-sm text-muted-foreground"
                        :style="{
                            width: `${vehicleColumnWidth + 300}px`,
                            paddingLeft: `${vehicleColumnWidth + 16}px`,
                        }"
                    >
                        {{ t('No vehicles match these filters') }}
                    </div>
                    <div
                        v-for="row in visibleTimelineRows"
                        :key="row.id"
                        :data-timeline-vehicle="row.id"
                        class="timeline-vehicle-row group relative flex border-b"
                        :style="rowStyle(row)"
                        @mouseleave="clearHoveredCell(row.id)"
                    >
                        <div
                            class="timeline-vehicle-label sticky left-0 z-20 flex min-w-0 shrink-0 items-center gap-1.5 border-r px-2 py-2"
                            :style="{ width: `${vehicleColumnWidth}px` }"
                        >
                            <!-- Bike icon: hidden, rises from transparency beside the name while the row is hovered. -->
                            <span
                                v-if="row.icon_url && rowIcons"
                                class="timeline-row-icon"
                                aria-hidden="true"
                                ><img :src="row.icon_url" loading="lazy" alt=""
                            /></span>
                            <span
                                class="shrink-0 rounded-full"
                                :style="{
                                    width: `${4 * zoom}px`,
                                    height: `${28 * zoom}px`,
                                    backgroundColor: vehicleRowColor(row.id),
                                }"
                            />
                            <div
                                class="min-w-0 flex-1"
                                :class="
                                    display.compact
                                        ? 'flex items-center gap-1'
                                        : ''
                                "
                            >
                                <div class="min-w-0 flex-1">
                                    <div
                                        class="flex min-w-0 items-center gap-1"
                                    >
                                        <Link
                                            v-if="canManage"
                                            :href="`/vehicles/${row.id}/edit`"
                                            class="timeline-name block w-full min-w-0 text-xs font-bold whitespace-nowrap"
                                            :title="row.name"
                                            :aria-label="
                                                t('Edit :vehicle', {
                                                    vehicle: row.name,
                                                })
                                            "
                                            ><TimelineVehicleName
                                                :name="row.name"
                                                :stacked="narrowVehicleColumn"
                                        /></Link>
                                        <span
                                            v-else
                                            class="timeline-name block w-full min-w-0 text-xs font-bold whitespace-nowrap"
                                            :title="row.name"
                                            ><TimelineVehicleName
                                                :name="row.name"
                                                :stacked="narrowVehicleColumn"
                                        /></span>
                                        <!-- Short mark beside the name; the full word shows on hover. -->
                                        <span
                                            v-if="
                                                !row.is_active ||
                                                !row.is_visible
                                            "
                                            class="timeline-vehicle-flag relative shrink-0 rounded border px-1 py-0.5 text-[9px] leading-none font-medium text-muted-foreground"
                                            :title="
                                                t(
                                                    !row.is_active
                                                        ? 'inactive'
                                                        : 'internal',
                                                )
                                            "
                                            tabindex="0"
                                        >
                                            <span
                                                class="timeline-vehicle-flag-short"
                                                >{{
                                                    t(
                                                        !row.is_active
                                                            ? 'OFF'
                                                            : 'INT',
                                                    )
                                                }}</span
                                            >
                                            <span
                                                class="timeline-vehicle-flag-full"
                                                aria-hidden="true"
                                                >{{
                                                    t(
                                                        !row.is_active
                                                            ? 'inactive'
                                                            : 'internal',
                                                    )
                                                }}</span
                                            >
                                        </span>
                                    </div>
                                </div>
                                <TimelineVehicleInfo
                                    v-if="display.compact"
                                    :vehicle="row"
                                    :zoom="zoom"
                                    :can-edit="canManage"
                                    @update:open="vehicleInfoOpen = $event"
                                />
                                <div
                                    v-else
                                    class="mt-1 flex items-center gap-1"
                                >
                                    <div class="min-w-0 flex-1">
                                        <p
                                            v-if="!display.compact"
                                            class="timeline-vehicle-details text-[11px] leading-4 [overflow-wrap:anywhere] break-words text-muted-foreground"
                                            :title="vehicleDetails(row)"
                                        >
                                            <span>{{ t(row.type) }}</span>
                                            <span v-if="row.category">
                                                · {{ row.category.name }}</span
                                            >
                                            <span v-if="row.inventory_code">
                                                · {{ row.inventory_code }}</span
                                            >
                                        </p>
                                    </div>
                                    <TimelineVehicleInfo
                                        :vehicle="row"
                                        :zoom="zoom"
                                        :can-edit="canManage"
                                        @update:open="vehicleInfoOpen = $event"
                                    />
                                </div>
                            </div>
                        </div>

                        <template
                            v-for="(date, index) in timeline.dates"
                            :key="date.date"
                        >
                            <button
                                v-if="
                                    maintenanceMode ||
                                    (row.is_active && isCellFree(row, index))
                                "
                                type="button"
                                :data-day-index="index"
                                class="timeline-day relative shrink-0 self-stretch border-r p-0 focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-emerald-600"
                                :class="[
                                    date.is_weekend
                                        ? 'timeline-weekend-cell'
                                        : '',
                                    date.date.endsWith('-01') && index > 0
                                        ? 'timeline-month-start'
                                        : '',
                                    weekStarts.has(index)
                                        ? 'timeline-week-start'
                                        : '',
                                    date.is_today
                                        ? 'bg-cyan-50/50 dark:bg-cyan-950/30'
                                        : '',
                                    ...cellSelectionClasses(row, index),
                                ]"
                                :style="{ width: `${dayWidth}px` }"
                                :title="
                                    cellSelectionLabel(row, date.date, index)
                                "
                                :aria-label="
                                    cellSelectionLabel(row, date.date, index)
                                "
                                :aria-pressed="isCellSelected(row, index)"
                                @mouseenter="previewTimelineDate(row, index)"
                                @focus="previewTimelineDate(row, index)"
                                @blur="clearHoveredCell(row.id)"
                                @click="
                                    handleDateClick(
                                        $event,
                                        row,
                                        date.date,
                                        index,
                                    )
                                "
                            >
                                <span
                                    v-if="
                                        row.partial_day_indices?.includes(index)
                                    "
                                    data-partial-day-select
                                    class="absolute right-0 bottom-0 z-20 flex size-6 items-center justify-center rounded-sm border border-emerald-600 bg-background text-emerald-700 transition-colors duration-[350ms] hover:bg-accent motion-reduce:transition-none"
                                    aria-hidden="true"
                                    >+</span
                                >
                                <Plus
                                    class="timeline-cell-add pointer-events-none absolute left-1/2 -translate-x-1/2 opacity-0 transition-opacity duration-[350ms] motion-reduce:transition-none"
                                    :class="
                                        timelineHasHistoryAt(
                                            row.occupancies,
                                            index,
                                        )
                                            ? 'bottom-1.5'
                                            : 'top-1/2 -translate-y-1/2'
                                    "
                                    aria-hidden="true"
                                    :style="{
                                        width: `${14 * zoom}px`,
                                        height: `${14 * zoom}px`,
                                    }"
                                />
                            </button>
                            <div
                                v-else
                                class="timeline-day shrink-0 self-stretch border-r"
                                :data-day-index="index"
                                @mouseenter="setHoveredColumn(index)"
                                :class="[
                                    date.is_weekend
                                        ? 'timeline-weekend-cell'
                                        : '',
                                    date.date.endsWith('-01') && index > 0
                                        ? 'timeline-month-start'
                                        : '',
                                    weekStarts.has(index)
                                        ? 'timeline-week-start'
                                        : '',
                                    date.is_today
                                        ? 'bg-cyan-50/50 dark:bg-cyan-950/30'
                                        : '',
                                ]"
                                :style="{ width: `${dayWidth}px` }"
                                :title="
                                    !row.is_active && isCellFree(row, index)
                                        ? t(
                                              'Inactive vehicles cannot be booked.',
                                          )
                                        : undefined
                                "
                            />
                        </template>

                        <template
                            v-for="occupancy in occupancyLanes(
                                row.occupancies,
                                timeline.range.starts_on,
                            )"
                            :key="occupancy.id"
                        >
                            <a
                                v-if="occupancy.booking_public_id"
                                :href="bookingHref(occupancy.booking_public_id)"
                                @click="openBookingPeek($event, occupancy)"
                                @contextmenu="
                                    onBookingContextMenu($event, occupancy)
                                "
                                @pointerdown="startLongPress($event, occupancy)"
                                @pointermove="moveLongPress"
                                @pointerup="cancelLongPress"
                                @pointercancel="cancelLongPress"
                                @pointerleave="cancelLongPress"
                                class="timeline-occupancy absolute z-10 flex items-center overflow-hidden rounded-sm border px-2 text-xs font-semibold shadow-xs transition-colors duration-[350ms] hover:underline focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-ring motion-reduce:transition-none"
                                :class="[
                                    occupancyClass(occupancy),
                                    { 'pointer-events-none': maintenanceMode },
                                ]"
                                :style="occupancyStyle(occupancy)"
                                :title="occupancyTitle(occupancy)"
                                :aria-label="occupancyTitle(occupancy)"
                                :data-timeline-status="occupancy.status"
                                :data-booking-id="occupancy.booking_public_id"
                                :tabindex="maintenanceMode ? -1 : undefined"
                            >
                                <span class="min-w-0 shrink truncate">{{
                                    timelineEntryLabel(occupancy, t)
                                }}</span>
                                <span
                                    v-if="occupancyDates(occupancy)"
                                    class="timeline-occupancy-dates"
                                    >{{ occupancyDates(occupancy) }}</span
                                >
                            </a>
                            <button
                                v-else-if="canManage"
                                type="button"
                                class="timeline-occupancy absolute z-10 flex items-center overflow-hidden rounded-sm border px-2 text-xs font-semibold shadow-xs transition-colors duration-[350ms] hover:underline focus-visible:outline-2 focus-visible:outline-ring motion-reduce:transition-none"
                                :class="[
                                    occupancyClass(occupancy),
                                    { 'pointer-events-none': maintenanceMode },
                                ]"
                                :style="occupancyStyle(occupancy)"
                                :title="occupancyTitle(occupancy)"
                                :data-timeline-status="occupancy.status"
                                :aria-label="`${occupancyTitle(occupancy)}. ${t('Remove maintenance block')}`"
                                :tabindex="maintenanceMode ? -1 : undefined"
                                @click="openMaintenance(row, occupancy)"
                            >
                                <span class="min-w-0 shrink truncate">{{
                                    occupancy.label
                                }}</span>
                                <span
                                    v-if="occupancyDates(occupancy)"
                                    class="timeline-occupancy-dates"
                                    >{{ occupancyDates(occupancy) }}</span
                                >
                            </button>
                            <div
                                v-else
                                class="timeline-occupancy absolute z-10 flex items-center overflow-hidden rounded-sm border px-2 text-xs font-semibold shadow-xs"
                                :class="occupancyClass(occupancy)"
                                :style="occupancyStyle(occupancy)"
                                :title="occupancyTitle(occupancy)"
                                :data-timeline-status="occupancy.status"
                                data-maintenance-readonly
                            >
                                <span class="min-w-0 shrink truncate">{{
                                    occupancy.label
                                }}</span>
                                <span
                                    v-if="occupancyDates(occupancy)"
                                    class="timeline-occupancy-dates"
                                    >{{ occupancyDates(occupancy) }}</span
                                >
                            </div>
                        </template>
                    </div>
                </div>
            </div>
        </section>
    </div>

    <TimelineBookingSheet
        :open="bookingSheetOpen"
        :selection="bookingSelection"
        :return-to="appliedTimelineHref"
        :status-colors="statusColors"
        @update:open="handleBookingSheetOpen"
    />
    <TimelineBookingPeek
        v-model:open="peekOpen"
        v-model:mode="peekMode"
        :public-id="peekBookingId"
        :href="peekBookingId ? bookingHref(peekBookingId) : null"
        :return-to="appliedTimelineHref"
        :initial-action="peekAction"
        :action-key="peekActionKey"
    />
    <TimelineBookingMenu
        v-model:open="menuOpen"
        :public-id="menuBookingId"
        :x="menuPoint.x"
        :y="menuPoint.y"
        @pick="onBookingMenuPick"
    />
    <TimelineMaintenanceDialog
        :open="maintenanceSheetOpen"
        :selection="bookingSelection"
        :occupancy="selectedMaintenance"
        @update:open="
            (open) => {
                if (!open) clearTimelineSelection();
            }
        "
    />
</template>

<style>
/* A non-scrolling overflow:hidden layout ancestor traps position:sticky.
   Clip horizontal overflow without creating a second vertical scroll container. */
main:has(> .timeline-page) {
    min-width: 0;
    overflow-x: clip;
    overflow-y: visible;
}
.timeline-page {
    --timeline-base: var(--background);
}
.dark .timeline-page {
    --timeline-base: #111313;
}
.timeline-collapse {
    display: grid;
    grid-template-rows: 1fr;
    opacity: 1;
    transition:
        grid-template-rows 350ms ease,
        opacity 350ms ease;
}
.timeline-collapse.is-collapsed {
    grid-template-rows: 0fr;
    opacity: 0;
}
.timeline-range-active {
    background: #173d79 !important;
    border-color: #3988ff !important;
    color: white !important;
    box-shadow: 0 0 0 1px #3988ff44;
}
.timeline-month {
    background: color-mix(in srgb, #55c5a8 10%, var(--background));
}
/* Top menu and grid are two separate panels. */
.timeline-toolbar,
.timeline-page:not([data-fullscreen]) > .timeline-grid-panel {
    margin: 12px 12px 0;
    border: 1px solid var(--border);
    border-radius: 14px;
    overflow: clip;
}
.timeline-page:not([data-fullscreen]) > .timeline-grid-panel {
    margin-bottom: 12px;
}
.timeline-toolbar > :last-child {
    border-bottom: 0;
}
@media (min-width: 640px) {
    .timeline-toolbar,
    .timeline-page:not([data-fullscreen]) > .timeline-grid-panel {
        margin-inline: 16px;
    }
}
.timeline-month {
    position: relative;
    border-left: 2px solid transparent;
    transition:
        background-color 250ms ease,
        color 250ms ease,
        box-shadow 250ms ease;
}
.timeline-month + .timeline-month {
    border-left: 1px solid color-mix(in srgb, currentColor 14%, transparent);
}
.timeline-month.timeline-month-change {
    border-left: 2px solid color-mix(in srgb, currentColor 45%, transparent);
}
.timeline-month:hover,
.timeline-month.timeline-month-hover {
    background: color-mix(in srgb, #55c5a8 26%, var(--background));
    box-shadow: inset 0 -2px 0 #55c5a8;
}
.dark .timeline-month:hover,
.dark .timeline-month.timeline-month-hover {
    background: #2c3534;
    color: #ffffff;
}
/* The first day of a month: a strong line through the head and every row. */
.timeline-date-head.timeline-month-start,
.timeline-day.timeline-month-start {
    border-left: 2px solid color-mix(in srgb, #55c5a8 70%, transparent) !important;
}
/* Weekends: a deeper wash and a light frame so Saturday + Sunday read as a block. */
.timeline-date-head.timeline-weekend-head,
.timeline-day.timeline-weekend-cell {
    background-image: linear-gradient(
        color-mix(in srgb, #3988ff 9%, transparent),
        color-mix(in srgb, #ec4899 7%, transparent)
    );
}
/* Vehicle flag (internal / inactive): short beside the name, full on hover. */
.timeline-vehicle-flag {
    cursor: default;
    letter-spacing: 0.04em;
}
.timeline-vehicle-flag-full {
    position: absolute;
    top: 50%;
    right: 0;
    z-index: 30;
    padding: 3px 6px;
    border: 1px solid var(--border);
    border-radius: 4px;
    background: var(--popover);
    color: var(--popover-foreground);
    white-space: nowrap;
    opacity: 0;
    pointer-events: none;
    transform: translateY(-50%) scale(0.92);
    transition:
        opacity 180ms ease,
        transform 180ms ease;
}
.timeline-vehicle-flag:hover .timeline-vehicle-flag-full,
.timeline-vehicle-flag:focus-visible .timeline-vehicle-flag-full {
    opacity: 1;
    transform: translateY(-50%) scale(1);
}
.dark .timeline-month {
    background: #222626;
    color: #d9e6e2;
    border-color: #414b48;
}
.dark .timeline-date-head,
.dark .timeline-vehicle-head {
    background: #171919;
}
.timeline-grid-font,
.timeline-grid-font * {
    /* Grid only: the top menu keeps the panel font. --admin-timeline-font is
       the timeline font chosen in Design & colors. */
    font-family:
        var(--admin-timeline-font, 'Rajdhani'), ui-sans-serif, system-ui,
        sans-serif;
    font-weight: 700;
}
.timeline-vehicle-row {
    background: color-mix(in srgb, var(--bike-color) 19%, var(--timeline-base));
}
.timeline-compact-header-controls {
    display: grid !important;
    grid-template-columns: max-content auto;
    width: 100%;
}
.timeline-compact-period-grid {
    display: flex !important;
}
.timeline-compact-fullscreen {
    justify-self: end;
    align-self: center;
}
.timeline-compact-tool-grid {
    display: grid !important;
    grid-template-columns: minmax(0, 1fr) auto auto auto;
    grid-template-areas: 'zoom icons toggle details';
}
.timeline-compact-icons {
    grid-area: icons;
}
.timeline-compact-zoom {
    grid-area: zoom;
}
.timeline-compact-toggle {
    grid-area: toggle;
}
.timeline-compact-details {
    grid-area: details;
}
.timeline-vehicle-label {
    background: color-mix(in srgb, var(--bike-color) 24%, var(--background));
}
.dark .timeline-vehicle-label {
    background: color-mix(in srgb, var(--bike-color) 24%, #151717);
}
.timeline-date-head.timeline-weekend-head {
    background-color: color-mix(in srgb, black 14%, var(--background));
    border: 1px solid #252a2a;
}
.dark .timeline-date-head.timeline-weekend-head {
    background-color: color-mix(in srgb, black 14%, #171919);
    border-color: #252a2a;
}
.timeline-day.timeline-weekend-cell {
    background-color: color-mix(
        in srgb,
        black 14%,
        color-mix(in srgb, var(--bike-color) 19%, var(--timeline-base))
    );
    border: 1px solid #252a2a;
}
/* Weekend day names: a quiet tint of their own colour, no outline. */
.timeline-saturday-label {
    color: color-mix(in srgb, #5b8def 60%, var(--muted-foreground)) !important;
}
.timeline-sunday-label {
    color: color-mix(in srgb, #e0719f 60%, var(--muted-foreground)) !important;
}
.timeline-vehicle-row,
.timeline-vehicle-label,
.timeline-day,
.timeline-date-head,
.timeline-name {
    transition:
        background-color 350ms ease,
        box-shadow 350ms ease,
        border-color 350ms ease,
        color 350ms ease;
}
.timeline-vehicle-row:hover,
.timeline-vehicle-row:focus-within {
    background: color-mix(in srgb, var(--bike-color) 48%, var(--timeline-base));
}
.timeline-vehicle-row:hover .timeline-vehicle-label,
.timeline-vehicle-row:focus-within .timeline-vehicle-label {
    background: color-mix(in srgb, var(--bike-color) 54%, var(--background));
}
.dark .timeline-vehicle-row:hover .timeline-vehicle-label,
.dark .timeline-vehicle-row:focus-within .timeline-vehicle-label {
    background: color-mix(in srgb, var(--bike-color) 54%, #151717);
}
.timeline-day:hover,
.timeline-day:focus-visible {
    background: color-mix(in srgb, var(--bike-color) 92%, white);
    box-shadow:
        inset 0 0 0 1px color-mix(in srgb, var(--bike-color) 45%, white),
        0 0 10px #3988ff88;
}
.timeline-day:focus-visible .timeline-cell-add {
    opacity: 0.8;
}
@media (hover: hover) and (pointer: fine) {
    .timeline-day:hover .timeline-cell-add {
        opacity: 0.65;
    }
}
/* Выходные тоже подсвечиваются, когда курсор на строке байка */
.timeline-vehicle-row:hover .timeline-day.timeline-weekend-cell,
.timeline-vehicle-row:focus-within .timeline-day.timeline-weekend-cell {
    background-color: color-mix(
        in srgb,
        black 10%,
        color-mix(in srgb, var(--bike-color) 48%, var(--timeline-base))
    );
}
/* Сама ячейка под курсором остаётся ярче всех */
.timeline-vehicle-row .timeline-day.timeline-weekend-cell:hover,
.timeline-vehicle-row .timeline-day.timeline-weekend-cell:focus-visible {
    background: color-mix(in srgb, var(--bike-color) 92%, white);
}
/* Hovered day: a filled head with an accent underline and a soft column
   through every row (--timeline-highlight follows the design style). */
.timeline-page {
    --timeline-highlight: var(--admin-accent, #3988ff);
}
.timeline-date-hover,
.timeline-date-head:hover {
    background-color: color-mix(
        in srgb,
        var(--timeline-highlight) 24%,
        var(--background)
    ) !important;
    box-shadow:
        inset 0 -3px 0 var(--timeline-highlight),
        inset 1px 0 0
            color-mix(in srgb, var(--timeline-highlight) 55%, transparent),
        inset -1px 0 0
            color-mix(in srgb, var(--timeline-highlight) 55%, transparent);
    color: var(--foreground);
}
.timeline-day.timeline-day-column-hover {
    box-shadow:
        inset 0 0 0 9999px
            color-mix(in srgb, var(--timeline-highlight) 11%, transparent),
        inset 1px 0 0
            color-mix(in srgb, var(--timeline-highlight) 40%, transparent),
        inset -1px 0 0
            color-mix(in srgb, var(--timeline-highlight) 40%, transparent);
}
/* On a hovered row the label turns light: keep the INT / OFF flag readable. */
.timeline-vehicle-row:is(:hover, :focus-within) .timeline-vehicle-flag {
    border-color: rgb(0 0 0 / 0.35);
    background: rgb(0 0 0 / 0.55);
    color: #ffffff;
}
/* Dates inside a booking bar: lighter than the name and the first to give
   way when the bar is short. */
.timeline-occupancy-dates {
    margin-left: 0.6em;
    min-width: 0;
    flex-shrink: 100;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    font-weight: 500;
    font-variant-numeric: tabular-nums;
    opacity: 0.72;
}
.timeline-occupancy-dates::before {
    content: '·';
    margin-right: 0.6em;
    opacity: 0.6;
}
/* The free cell under the pointer: an accent ring and an outer glow, raised
   above its neighbours so they do not cover the glow. */
.timeline-vehicle-row button.timeline-day:is(:hover, :focus-visible) {
    z-index: 6;
    box-shadow:
        inset 0 0 0 2px var(--timeline-highlight),
        0 0 0 1px color-mix(in srgb, var(--timeline-highlight) 55%, white),
        0 0 14px 3px
            color-mix(in srgb, var(--timeline-highlight) 70%, transparent),
        0 0 30px 8px
            color-mix(in srgb, var(--timeline-highlight) 30%, transparent);
}
@media (prefers-reduced-motion: no-preference) {
    .timeline-vehicle-row button.timeline-day:hover {
        animation: timeline-cell-glow 1.6s ease-in-out infinite alternate;
    }
}
@keyframes timeline-cell-glow {
    to {
        box-shadow:
            inset 0 0 0 2px var(--timeline-highlight),
            0 0 0 1px color-mix(in srgb, var(--timeline-highlight) 70%, white),
            0 0 18px 5px
                color-mix(in srgb, var(--timeline-highlight) 85%, transparent),
            0 0 38px 12px
                color-mix(in srgb, var(--timeline-highlight) 38%, transparent);
    }
}
/* Weeks: a thin line before every Monday. */
.timeline-date-head.timeline-week-start,
.timeline-day.timeline-week-start {
    border-left: 1px solid rgb(0 0 0 / 0.22);
}
.dark .timeline-date-head.timeline-week-start,
.dark .timeline-day.timeline-week-start {
    border-left-color: rgb(255 255 255 / 0.16);
}
.timeline-name {
    font-family: var(--admin-timeline-font, 'Rajdhani'), sans-serif;
    font-weight: 700;
    min-height: 24px;
    padding: calc(1px * var(--timeline-zoom, 1))
        calc(7px * var(--timeline-zoom, 1));
    border: 1px solid color-mix(in srgb, var(--paint-color) 48%, #777e7b);
    border-radius: 6px;
    background: var(--background);
    box-shadow: 0 0 0 1px color-mix(in srgb, var(--paint-color) 22%, #303534);
}
.dark .timeline-name {
    background: #131515;
}
.timeline-vehicle-row:hover .timeline-name,
.timeline-name:focus-visible {
    border-color: var(--paint-color);
    box-shadow:
        0 0 0 2px color-mix(in srgb, var(--paint-color) 72%, #e7eeeb),
        0 0 16px color-mix(in srgb, var(--paint-color) 85%, transparent),
        0 0 34px color-mix(in srgb, var(--paint-color) 58%, transparent);
}
.timeline-paint-word {
    display: inline-grid;
    vertical-align: baseline;
    color: #000000;
    font-weight: 700;
    --paint-stroke: var(--paint-ink);
    --paint-glow: var(--paint-ink);
}
.timeline-paint-outline,
.timeline-paint-fill {
    grid-area: 1 / 1;
}
.timeline-paint-outline {
    /* A foreground glyph covers the inward half even without paint-order. */
    -webkit-text-stroke: 2px var(--paint-stroke);
    paint-order: stroke fill;
    text-shadow:
        0 0 4px var(--paint-glow),
        0 0 10px var(--paint-glow);
}
.timeline-paint-fill {
    position: relative;
    -webkit-text-stroke: 0;
    text-shadow: none;
}
@supports not (-webkit-text-stroke: 1px white) {
    .timeline-paint-outline {
        text-shadow:
            -1px 0 var(--paint-stroke),
            1px 0 var(--paint-stroke),
            0 -1px var(--paint-stroke),
            0 1px var(--paint-stroke),
            0 0 6px var(--paint-glow);
    }
}
.timeline-paint-black {
    --paint-stroke: #aeb4bc;
    --paint-glow: #aeb4bc;
}
/* The grid owns pinch and mouse drag. Native single-finger panning stays
   available; no transform scaling keeps geometry and hit targets aligned. */
.timeline-scroll-area {
    touch-action: pan-x pan-y;
}
.timeline-scroll-area.timeline-panning {
    cursor: grabbing;
    user-select: none;
}
.timeline-vehicle-head button {
    min-width: 32px !important;
    min-height: 32px;
    flex-shrink: 0;
    font-size: max(10px, calc(12px * var(--timeline-zoom, 1))) !important;
}
.timeline-vehicle-head button svg {
    min-width: 12px;
    min-height: 12px;
}
/* Keep today's indicator and selected date states above the weekend wash. */
.timeline-day.bg-cyan-50\/50 {
    background-color: color-mix(in srgb, #22d3ee 14%, var(--timeline-base));
}
.timeline-name,
.timeline-month,
.timeline-date-head,
.timeline-occupancy {
    font-size: calc(12px * var(--timeline-zoom, 1));
    line-height: calc(16px * var(--timeline-zoom, 1));
}
.timeline-name span {
    line-height: inherit;
}
.timeline-date-head > span {
    font-size: calc(10px * var(--timeline-zoom, 1));
}
.timeline-vehicle-details {
    font-size: calc(11px * var(--timeline-zoom, 1));
    line-height: calc(16px * var(--timeline-zoom, 1));
}
.timeline-vehicle-label {
    padding-block: calc(2px * var(--timeline-zoom, 1));
    padding-inline: calc(8px * var(--timeline-zoom, 1));
    gap: calc(6px * var(--timeline-zoom, 1));
}
.timeline-occupancy {
    padding-inline: calc(8px * var(--timeline-zoom, 1));
    /* A long press opens the quick-action menu, not the iOS link preview. */
    -webkit-touch-callout: none;
    user-select: none;
    transition:
        background-color 350ms ease,
        border-color 350ms ease,
        color 350ms ease;
}
.timeline-vehicle-info[data-state='open'] {
    animation: timeline-info-in 350ms ease;
}
.timeline-vehicle-info[data-state='closed'] {
    animation: timeline-info-out 350ms ease;
}
@keyframes timeline-info-in {
    from {
        opacity: 0;
        transform: translateY(4px);
    }
    to {
        opacity: 1;
        transform: translateY(0);
    }
}
@keyframes timeline-info-out {
    from {
        opacity: 1;
    }
    to {
        opacity: 0;
    }
}
@media (prefers-reduced-motion: reduce) {
    .timeline-page *,
    .timeline-collapse,
    .timeline-vehicle-info {
        transition: none !important;
        animation: none !important;
    }
}
</style>
