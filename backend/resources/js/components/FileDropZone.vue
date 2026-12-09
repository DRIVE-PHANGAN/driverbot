<script setup lang="ts">
import { ImagePlus, LoaderCircle } from '@lucide/vue';
import { ref } from 'vue';
import { useLocale } from '@/composables/useLocale';

const props = withDefaults(
    defineProps<{
        id: string;
        accept?: string;
        multiple?: boolean;
        disabled?: boolean;
        busy?: boolean;
        hint?: string;
        selected?: string | null;
    }>(),
    {
        selected: null,
        accept: 'image/jpeg,image/png,image/webp',
        multiple: false,
        disabled: false,
        busy: false,
        hint: '',
    },
);

const emit = defineEmits<{ files: [files: File[]] }>();
const { t } = useLocale();
const input = ref<HTMLInputElement | null>(null);
const dragging = ref(false);
const rejected = ref('');
let depth = 0;

function accepted(file: File): boolean {
    const types = props.accept.split(',').map((type) => type.trim());

    return types.includes(file.type);
}

function deliver(list: FileList | null | undefined): void {
    rejected.value = '';

    if (!list || props.disabled || props.busy) {
        return;
    }

    const all = Array.from(list);
    const files = all.filter(accepted);

    if (files.length < all.length) {
        rejected.value = props.accept.includes('pdf')
            ? t('Only PDF, JPG, PNG or WebP files can be uploaded.')
            : t('Only JPG, PNG or WebP images can be uploaded.');
    }

    if (files.length) {
        emit('files', props.multiple ? files : files.slice(0, 1));
    }
}

function onDragEnter(): void {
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
    deliver(event.dataTransfer?.files);
}

function onChange(event: Event): void {
    const target = event.target as HTMLInputElement;
    deliver(target.files);
    target.value = '';
}

function open(): void {
    if (!props.disabled && !props.busy) {
        input.value?.click();
    }
}

defineExpose({ open });
</script>

<template>
    <div>
        <label
            :for="id"
            data-file-drop-zone
            :data-dragging="dragging || undefined"
            class="flex min-h-24 cursor-pointer flex-col items-center justify-center gap-1 rounded-md border-2 border-dashed px-4 py-4 text-center text-sm transition-colors"
            :class="[
                dragging
                    ? 'border-primary bg-primary/10 text-foreground'
                    : 'border-muted-foreground/30 text-muted-foreground hover:border-muted-foreground/60 hover:bg-muted/40',
                disabled || busy ? 'cursor-not-allowed opacity-60' : '',
            ]"
            @dragenter.prevent="onDragEnter"
            @dragover.prevent
            @dragleave.prevent="onDragLeave"
            @drop.prevent="onDrop"
        >
            <LoaderCircle v-if="busy" class="size-5 animate-spin" />
            <ImagePlus v-else class="size-5" />
            <span class="font-medium">{{
                busy
                    ? t('Uploading…')
                    : accept.includes('pdf')
                      ? t('Drop a file here or click to choose')
                      : multiple
                        ? t('Drop images here or click to choose')
                        : t('Drop an image here or click to choose')
            }}</span>
            <span
                v-if="selected"
                class="max-w-full truncate text-xs text-foreground"
                data-file-drop-selected
                >{{ t('Selected: :name', { name: selected }) }}</span
            >
            <span v-else-if="hint" class="text-xs">{{ hint }}</span>
            <input
                :id="id"
                ref="input"
                type="file"
                class="sr-only"
                :accept="accept"
                :multiple="multiple"
                :disabled="disabled || busy"
                @change="onChange"
            />
        </label>
        <p v-if="rejected" role="alert" class="mt-1 text-sm text-destructive">
            {{ rejected }}
        </p>
    </div>
</template>
