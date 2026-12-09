<script setup lang="ts">
import { ChevronDown, ChevronUp } from '@lucide/vue';
import { useLocale } from '@/composables/useLocale';

defineProps<{ canUp: boolean; canDown: boolean }>();
const emit = defineEmits<{ up: []; down: [] }>();
const { t } = useLocale();
</script>

<template>
    <!-- Lives inside a <summary>: clicks must not toggle the panel. -->
    <span class="panel-move" data-panel-move>
        <button
            type="button"
            :disabled="!canUp"
            :aria-label="t('Move section up')"
            :title="t('Move section up')"
            @click.prevent.stop="emit('up')"
        >
            <ChevronUp class="size-4" />
        </button>
        <button
            type="button"
            :disabled="!canDown"
            :aria-label="t('Move section down')"
            :title="t('Move section down')"
            @click.prevent.stop="emit('down')"
        >
            <ChevronDown class="size-4" />
        </button>
    </span>
</template>

<style scoped>
.panel-move {
    float: right;
    display: inline-flex;
    gap: 4px;
    margin-left: 12px;
}
.panel-move button {
    display: grid;
    width: 32px;
    height: 32px;
    place-items: center;
    border: 1px solid var(--border);
    border-radius: 6px;
    background: var(--card);
    color: var(--muted-foreground);
    cursor: pointer;
}
.panel-move button:hover:not(:disabled) {
    color: var(--foreground);
    border-color: var(--muted-foreground);
}
.panel-move button:disabled {
    opacity: 0.35;
    cursor: default;
}
</style>
