<script setup lang="ts">
import { ImagePlus, LoaderCircle, Save, Trash2 } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import AdminSelect from '@/components/AdminSelect.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useLocale } from '@/composables/useLocale';
import { adminRequest, csrfHeaders } from '@/lib/adminRequest';
import type { CategoryOption, PresetOption, VehicleListItem } from '@/types';

const props = defineProps<{
    vehicle: VehicleListItem;
    categories: CategoryOption[];
    presets: PresetOption[];
}>();
const emit = defineEmits<{ saved: [] }>();
const { t } = useLocale();

const accepted = ['image/jpeg', 'image/png', 'image/webp'];
const name = ref(props.vehicle.name);
const categoryId = ref<number | null>(props.vehicle.category?.id ?? null);
const presetId = ref<number | null>(props.vehicle.pricing_preset_id ?? null);
const iconUrl = ref<string | null>(props.vehicle.icon_url ?? null);
const saving = ref(false);
const uploading = ref(false);
const dragging = ref(false);
const error = ref('');
const success = ref('');
const fileInput = ref<HTMLInputElement | null>(null);
let depth = 0;

watch(
    () => props.vehicle,
    (vehicle) => {
        name.value = vehicle.name;
        categoryId.value = vehicle.category?.id ?? null;
        presetId.value = vehicle.pricing_preset_id ?? null;
        iconUrl.value = vehicle.icon_url ?? null;
    },
);

const categoryOptions = computed(() => [
    { value: null, label: t('Uncategorized') },
    ...props.categories
        .filter(
            (category) =>
                category.type === null || category.type === props.vehicle.type,
        )
        .map((category) => ({ value: category.id, label: category.name })),
]);
const presetOptions = computed(() => [
    { value: null, label: t('Individual vehicle prices') },
    ...props.presets
        .filter(
            (preset) =>
                preset.vehicle_type === null ||
                preset.vehicle_type === props.vehicle.type,
        )
        .map((preset) => ({ value: preset.id, label: preset.name })),
]);
const detailsChanged = computed(
    () =>
        name.value.trim() !== props.vehicle.name ||
        categoryId.value !== (props.vehicle.category?.id ?? null),
);
const presetChanged = computed(
    () => presetId.value !== (props.vehicle.pricing_preset_id ?? null),
);
const dirty = computed(() => detailsChanged.value || presetChanged.value);

function message(cause: unknown, fallback: string): string {
    return cause instanceof Error && cause.message ? cause.message : fallback;
}

async function uploadIcon(file: File | undefined): Promise<void> {
    error.value = '';
    success.value = '';

    if (!file || uploading.value) {
        return;
    }

    if (!accepted.includes(file.type)) {
        error.value = t('Only JPG, PNG or WebP images can be uploaded.');

        return;
    }

    uploading.value = true;
    const body = new FormData();
    body.append('icon', file);

    try {
        const response = await fetch(`/vehicles/${props.vehicle.id}/icon`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', ...csrfHeaders() },
            body,
        });
        const result = await response.json().catch(() => ({}));

        if (!response.ok) {
            throw new Error(
                Object.values(result.errors ?? {})
                    .flat()
                    .join('\n') ||
                    result.message ||
                    `HTTP ${response.status}`,
            );
        }

        iconUrl.value = result.data?.icon_url ?? null;
        success.value = t('Icon uploaded.');
    } catch (cause) {
        error.value = message(cause, t('Unable to upload the icon.'));
    } finally {
        uploading.value = false;
    }
}

async function removeIcon(): Promise<void> {
    error.value = '';
    success.value = '';
    uploading.value = true;

    try {
        await adminRequest(`/vehicles/${props.vehicle.id}/icon`, 'DELETE');
        iconUrl.value = null;
        success.value = t('Icon deleted.');
    } catch (cause) {
        error.value = message(cause, t('Unable to delete the icon.'));
    } finally {
        uploading.value = false;
    }
}

function onDragEnter(event: DragEvent): void {
    if (!event.dataTransfer?.types.includes('Files')) {
        return;
    }

    depth += 1;
    dragging.value = true;
}

function onDragLeave(): void {
    depth = Math.max(0, depth - 1);
    dragging.value = depth > 0;
}

function onDrop(event: DragEvent): void {
    depth = 0;
    dragging.value = false;
    void uploadIcon(event.dataTransfer?.files?.[0]);
}

function onPick(event: Event): void {
    const target = event.target as HTMLInputElement;
    void uploadIcon(target.files?.[0]);
    target.value = '';
}

type PricingState = {
    calendar: { revision: string };
    data: {
        revision: number;
        preset: { id: number; version: number } | null;
    };
};

async function savePreset(): Promise<void> {
    const state = (await adminRequest(
        `/vehicles/${props.vehicle.id}/pricing`,
    )) as unknown as PricingState;
    const current = state.data.preset;

    if (presetId.value === null) {
        if (!current) {
            return;
        }

        await adminRequest(
            `/vehicles/${props.vehicle.id}/pricing-preset`,
            'DELETE',
            {
                preset_version: current.version,
                expected_pricing_preset_id: current.id,
                expected_vehicle_pricing_revision: state.data.revision,
                calendar_revision: state.calendar.revision,
            },
        );

        return;
    }

    const target = props.presets.find((preset) => preset.id === presetId.value);

    if (!target) {
        throw new Error(t('Choose a pricing preset.'));
    }

    await adminRequest(`/vehicles/${props.vehicle.id}/pricing-preset`, 'PUT', {
        preset_id: target.id,
        preset_version: target.version,
        expected_pricing_preset_id: current?.id ?? null,
        expected_vehicle_pricing_revision: state.data.revision,
        calendar_revision: state.calendar.revision,
    });
}

async function save(): Promise<void> {
    if (!dirty.value || saving.value) {
        return;
    }

    error.value = '';
    success.value = '';

    if (name.value.trim() === '') {
        error.value = t('Enter a vehicle name.');

        return;
    }

    saving.value = true;

    try {
        if (detailsChanged.value) {
            await adminRequest(`/vehicles/${props.vehicle.id}/quick`, 'PATCH', {
                name: name.value.trim(),
                category_id: categoryId.value,
            });
        }

        if (presetChanged.value) {
            await savePreset();
        }

        success.value = t('Saved.');
        emit('saved');
    } catch (cause) {
        error.value = message(cause, t('Unable to save changes.'));
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <div
        class="grid grid-cols-[4rem_minmax(0,1fr)_minmax(0,1fr)] items-start gap-x-3 gap-y-2"
        data-fleet-row-editor
    >
        <div class="row-span-3 space-y-1">
            <label
                :for="`fleet-icon-${vehicle.id}`"
                data-fleet-icon-drop
                :data-dragging="dragging || undefined"
                :title="t('Drop an icon here or click to choose')"
                class="grid h-12 w-16 cursor-pointer place-items-center overflow-hidden rounded-md border-2 border-dashed transition-colors"
                :class="
                    dragging
                        ? 'border-primary bg-primary/10'
                        : 'border-muted-foreground/30 bg-muted hover:border-muted-foreground/60'
                "
                @dragenter.prevent="onDragEnter"
                @dragover.prevent
                @dragleave.prevent="onDragLeave"
                @drop.prevent="onDrop"
            >
                <LoaderCircle
                    v-if="uploading"
                    class="size-5 animate-spin text-muted-foreground"
                />
                <img
                    v-else-if="iconUrl"
                    :src="iconUrl"
                    :alt="t('Icon')"
                    class="h-full w-full object-contain"
                />
                <ImagePlus v-else class="size-5 text-muted-foreground" />
                <input
                    :id="`fleet-icon-${vehicle.id}`"
                    ref="fileInput"
                    type="file"
                    class="sr-only"
                    :accept="accepted.join(',')"
                    :disabled="uploading"
                    @change="onPick"
                />
            </label>
            <button
                v-if="iconUrl && !uploading"
                type="button"
                class="flex items-center gap-1 text-xs text-muted-foreground hover:text-destructive"
                @click="removeIcon"
            >
                <Trash2 class="size-3" />{{ t('Delete') }}
            </button>
        </div>
        <label class="col-span-2 space-y-1">
            <span class="text-xs text-muted-foreground">{{ t('Name') }}</span>
            <Input
                v-model="name"
                :disabled="saving"
                maxlength="255"
                @keydown.enter.prevent="save"
            />
        </label>
        <div class="space-y-1">
            <span class="text-xs text-muted-foreground">{{
                t('Category')
            }}</span>
            <AdminSelect
                v-model="categoryId"
                :aria-label="t('Category')"
                :options="categoryOptions"
            />
        </div>
        <div class="space-y-1">
            <span class="text-xs text-muted-foreground">{{
                t('Pricing preset')
            }}</span>
            <AdminSelect
                v-model="presetId"
                :aria-label="t('Pricing preset')"
                :options="presetOptions"
            />
            <p v-if="presetChanged" class="text-xs text-amber-700">
                {{
                    presetId === null
                        ? t('The vehicle keeps a copy of the preset prices.')
                        : t('Prices will be replaced by the preset prices.')
                }}
            </p>
        </div>
        <div class="col-span-2 flex flex-wrap items-center gap-3">
            <Button
                type="button"
                size="sm"
                :disabled="!dirty || saving"
                @click="save"
                ><LoaderCircle v-if="saving" class="animate-spin" /><Save
                    v-else
                />{{ t('Save') }}</Button
            >
            <p
                v-if="error"
                role="alert"
                class="text-sm whitespace-pre-line text-destructive"
            >
                {{ error }}
            </p>
            <p
                v-else-if="success"
                role="status"
                class="text-sm text-emerald-600"
            >
                {{ success }}
            </p>
        </div>
    </div>
</template>
