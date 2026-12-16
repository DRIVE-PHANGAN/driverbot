<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { usePasskeyVerify } from '@laravel/passkeys/vue';
import { Delete, ScanFace } from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useLocale } from '@/composables/useLocale';
import { pin as pinLogin } from '@/routes/login';

const PIN_LENGTH = 8;
const keyClass =
    'pin-tap mx-auto flex size-[4.75rem] flex-col items-center justify-center rounded-full bg-white/15 transition-colors duration-100 active:bg-white/40 disabled:opacity-60';
const plainKeyClass =
    'pin-tap mx-auto flex size-[4.75rem] flex-col items-center justify-center rounded-full text-white transition-opacity active:opacity-50 disabled:opacity-30';

const props = defineProps<{
    name: string;
    locked: boolean;
    error?: string;
}>();

const emit = defineEmits<{
    (event: 'use-password'): void;
}>();

const { t } = useLocale();
const digits = ref('');
const processing = ref(false);
const shake = ref(false);
const message = ref(props.error ?? '');

const keys = [
    { digit: '1', letters: '' },
    { digit: '2', letters: 'ABC' },
    { digit: '3', letters: 'DEF' },
    { digit: '4', letters: 'GHI' },
    { digit: '5', letters: 'JKL' },
    { digit: '6', letters: 'MNO' },
    { digit: '7', letters: 'PQRS' },
    { digit: '8', letters: 'TUV' },
    { digit: '9', letters: 'WXYZ' },
];

const {
    verify,
    isLoading: passkeyLoading,
    isSupported: passkeySupported,
    error: passkeyError,
} = usePasskeyVerify({
    onSuccess: (response) => {
        router.visit(response.redirect ?? '/dashboard');
    },
});

const status = computed(() => {
    if (passkeyError.value) {
        return passkeyError.value;
    }

    return message.value;
});

function fail(text: string): void {
    message.value = text;
    shake.value = true;
    window.setTimeout(() => {
        shake.value = false;
        digits.value = '';
    }, 450);
}

function submit(): void {
    processing.value = true;
    router.post(
        pinLogin.url(),
        { pin: digits.value },
        {
            preserveState: true,
            preserveScroll: true,
            onError: (errors) => {
                fail(errors.pin ?? t('Wrong PIN'));
            },
            onFinish: () => {
                processing.value = false;
            },
        },
    );
}

function press(digit: string): void {
    if (processing.value || props.locked || digits.value.length >= PIN_LENGTH) {
        return;
    }

    message.value = '';
    digits.value += digit;

    if (digits.value.length === PIN_LENGTH) {
        submit();
    }
}

function erase(): void {
    if (!processing.value) {
        digits.value = digits.value.slice(0, -1);
    }
}

function onKeydown(event: KeyboardEvent): void {
    if (/^\d$/.test(event.key)) {
        event.preventDefault();
        press(event.key);
    } else if (event.key === 'Backspace') {
        event.preventDefault();
        erase();
    }
}

onMounted(() => window.addEventListener('keydown', onKeydown));
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown));
</script>

<template>
    <div
        class="fixed inset-0 z-50 flex flex-col items-center justify-between overflow-y-auto bg-neutral-950 px-6 pt-[max(3rem,env(safe-area-inset-top))] pb-[max(1.5rem,env(safe-area-inset-bottom))] text-white select-none"
        data-test="pin-unlock"
    >
        <div class="flex w-full max-w-xs flex-col items-center text-center">
            <p class="text-sm text-white/60">
                {{ t('Hello, :name', { name }) }}
            </p>
            <h1 class="mt-2 text-xl font-medium">
                {{ locked ? t('PIN is turned off') : t('Enter PIN') }}
            </h1>

            <div
                class="mt-7 flex gap-3.5"
                :class="{ 'pin-shake': shake }"
                role="status"
                :aria-label="
                    t(':count of :total digits entered', {
                        count: digits.length,
                        total: PIN_LENGTH,
                    })
                "
            >
                <span
                    v-for="index in PIN_LENGTH"
                    :key="index"
                    class="size-3.5 rounded-full border border-white/80 transition-colors duration-150"
                    :class="index <= digits.length ? 'bg-white' : ''"
                />
            </div>

            <p
                class="mt-5 min-h-10 text-sm text-balance text-red-300"
                aria-live="polite"
            >
                {{
                    locked
                        ? t(
                              'The PIN was turned off after too many wrong attempts. Sign in with your password.',
                          )
                        : status
                }}
            </p>
        </div>

        <div
            v-if="!locked"
            class="grid w-full max-w-[18.5rem] grid-cols-3 gap-x-6 gap-y-4"
        >
            <button
                v-for="key in keys"
                :key="key.digit"
                type="button"
                :class="keyClass"
                :disabled="processing"
                :data-test="`pin-key-${key.digit}`"
                @click="press(key.digit)"
            >
                <span class="text-3xl leading-none font-light">{{
                    key.digit
                }}</span>
                <span
                    class="mt-0.5 h-3 text-[0.6rem] font-semibold tracking-[0.2em] text-white/70"
                    >{{ key.letters }}</span
                >
            </button>

            <button
                v-if="passkeySupported"
                type="button"
                :class="plainKeyClass"
                :disabled="passkeyLoading"
                :aria-label="t('Sign in with Face ID or a passkey')"
                data-test="pin-face-id"
                @click="verify"
            >
                <ScanFace class="size-8" />
                <span class="mt-1 text-[0.65rem] text-white/70">Face ID</span>
            </button>
            <span v-else />

            <button
                type="button"
                :class="keyClass"
                :disabled="processing"
                data-test="pin-key-0"
                @click="press('0')"
            >
                <span class="text-3xl leading-none font-light">0</span>
            </button>

            <button
                type="button"
                :class="plainKeyClass"
                :disabled="processing || digits.length === 0"
                :aria-label="t('Delete digit')"
                @click="erase"
            >
                <Delete class="size-7" />
            </button>
        </div>

        <div v-else class="flex w-full max-w-xs flex-col gap-3">
            <button
                v-if="passkeySupported"
                type="button"
                class="flex h-12 items-center justify-center gap-2 rounded-full bg-white/15 text-sm font-medium hover:bg-white/25"
                :disabled="passkeyLoading"
                @click="verify"
            >
                <ScanFace class="size-5" />
                {{ t('Sign in with Face ID or a passkey') }}
            </button>
        </div>

        <button
            type="button"
            class="mt-6 text-sm font-medium text-white/80 hover:text-white"
            data-test="pin-use-password"
            @click="emit('use-password')"
        >
            {{ t('Sign in with password') }}
        </button>
    </div>
</template>

<style scoped>
.pin-tap {
    -webkit-tap-highlight-color: transparent;
}

.pin-shake {
    animation: pin-shake 0.42s ease-in-out;
}

@keyframes pin-shake {
    0%,
    100% {
        transform: translateX(0);
    }
    20%,
    60% {
        transform: translateX(-10px);
    }
    40%,
    80% {
        transform: translateX(10px);
    }
}

@media (prefers-reduced-motion: reduce) {
    .pin-shake {
        animation: none;
    }
}
</style>
