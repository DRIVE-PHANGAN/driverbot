<script setup lang="ts">
import { Save, Trash2 } from '@lucide/vue';
import { computed, onMounted, ref } from 'vue';
import { useLocale } from '@/composables/useLocale';
import {
    readDisplayPreference,
    saveDisplayPreference,
} from '@/lib/displayPreferences';
import type { DisplayPreferenceKey } from '@/lib/displayPreferences';

// Named colour schemes are a personal preference saved in the administrator's account.
type Scheme = { name: string; values: Record<string, unknown> };

const props = defineProps<{
    storageKey: DisplayPreferenceKey;
    values: Record<string, unknown>;
}>();
const emit = defineEmits<{ apply: [values: Record<string, unknown>] }>();

const MAX_SCHEMES = 30;
const { t } = useLocale();
const schemes = ref<Scheme[]>([]);
const selected = ref('');
const name = ref('');
const trimmedName = computed(() => name.value.trim().slice(0, 40));
const willOverwrite = computed(() =>
    schemes.value.some((scheme) => scheme.name === trimmedName.value),
);

function persist(): void {
    saveDisplayPreference(props.storageKey, schemes.value);
}

onMounted(() => {
    const saved = readDisplayPreference(props.storageKey);

    if (!Array.isArray(saved)) {
        return;
    }

    schemes.value = saved
        .filter(
            (item): item is Scheme =>
                item !== null &&
                typeof item === 'object' &&
                typeof item.name === 'string' &&
                item.name.trim() !== '' &&
                item.values !== null &&
                typeof item.values === 'object',
        )
        .slice(0, MAX_SCHEMES);
});

function save(): void {
    if (trimmedName.value === '') {
        return;
    }

    const scheme: Scheme = {
        name: trimmedName.value,
        values: JSON.parse(JSON.stringify(props.values)) as Record<
            string,
            unknown
        >,
    };
    const index = schemes.value.findIndex((item) => item.name === scheme.name);

    if (index >= 0) {
        schemes.value[index] = scheme;
    } else {
        schemes.value = [...schemes.value, scheme].slice(-MAX_SCHEMES);
    }

    selected.value = scheme.name;
    name.value = '';
    persist();
}

function apply(): void {
    const scheme = schemes.value.find((item) => item.name === selected.value);

    if (scheme) {
        // The page validates the values before using them.
        emit('apply', scheme.values);
    }
}

function remove(): void {
    if (
        selected.value === '' ||
        !window.confirm(t('Delete this colour scheme?'))
    ) {
        return;
    }

    schemes.value = schemes.value.filter(
        (item) => item.name !== selected.value,
    );
    selected.value = '';
    persist();
}
</script>

<template>
    <div class="color-schemes" data-color-schemes>
        <label>
            <span>{{ t('Saved schemes') }}</span>
            <select v-model="selected" data-color-scheme-select @change="apply">
                <option value="">
                    {{
                        schemes.length
                            ? t('Choose a scheme')
                            : t('No saved schemes')
                    }}
                </option>
                <option
                    v-for="scheme in schemes"
                    :key="scheme.name"
                    :value="scheme.name"
                >
                    {{ scheme.name }}
                </option>
            </select>
        </label>
        <button
            type="button"
            :disabled="selected === ''"
            :title="t('Delete scheme')"
            data-color-scheme-delete
            @click="remove"
        >
            <Trash2 /><span class="sr-only">{{ t('Delete scheme') }}</span>
        </button>
        <label class="color-schemes-name">
            <span>{{ t('Scheme name') }}</span>
            <input
                v-model="name"
                type="text"
                maxlength="40"
                data-color-scheme-name
                @keydown.enter.prevent="save"
            />
        </label>
        <button
            type="button"
            :disabled="trimmedName === ''"
            data-color-scheme-save
            @click="save"
        >
            <Save />{{
                willOverwrite ? t('Overwrite scheme') : t('Save scheme')
            }}
        </button>
    </div>
</template>

<style scoped>
.color-schemes {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    gap: 10px;
    margin-top: 14px;
    border-top: 1px solid var(--scheme-line, var(--border));
    padding-top: 14px;
}
.color-schemes label {
    display: grid;
    gap: 6px;
    font-size: 12px;
}
.color-schemes label span {
    color: var(--scheme-muted, var(--muted-foreground));
}
.color-schemes-name {
    min-width: 160px;
}
.color-schemes select,
.color-schemes input,
.color-schemes button {
    height: 34px;
    border: 1px solid var(--scheme-line, var(--border));
    border-radius: 6px;
    background: var(--scheme-field, var(--background));
    padding: 0 10px;
    color: inherit;
    font-size: 13px;
}
.color-schemes select {
    min-width: 180px;
}
.color-schemes button {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-weight: 600;
    cursor: pointer;
}
.color-schemes button:disabled {
    cursor: default;
    opacity: 0.5;
}
.color-schemes button :deep(svg) {
    width: 15px;
    height: 15px;
}
</style>
