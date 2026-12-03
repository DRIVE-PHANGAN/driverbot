<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { Check, RotateCcw } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import CmsLeaveGuard from '@/components/website-cms/CmsLeaveGuard.vue';
import { useLocale } from '@/composables/useLocale';
import { renderTelegramTerms } from '@/lib/telegramTerms';

type BotLocale = 'ru' | 'en' | 'ua';
type MessageKey =
    | 'welcome_new'
    | 'welcome_back'
    | 'menu_title'
    | 'conditions_info'
    | 'about_info'
    | 'support_info'
    | 'support_call_text'
    | 'support_faq_text'
    | 'support_find_text';
type BotTexts = Partial<Record<BotLocale, Partial<Record<MessageKey, string>>>>;
type Defaults = Record<
    BotLocale,
    Record<MessageKey | 'booking_request_policy', string>
>;

const props = defineProps<{
    revision: number;
    draft: BotTexts;
    published: BotTexts;
    defaults: Defaults;
    locales: BotLocale[];
    messageKeys: MessageKey[];
    greetings: MessageKey[];
    textLimit: number;
    nameLimit: number;
    actions: { draft: string; publish: string };
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Bot texts', href: '/settings/bot-texts' }],
    },
});

const labels: Record<MessageKey, [string, string]> = {
    welcome_new: ['First visit', 'Первый вход'],
    welcome_back: ['Welcome back', 'Повторный вход'],
    menu_title: ['Main menu', 'Главное меню'],
    conditions_info: ['Rental terms', 'Условия аренды'],
    about_info: ['About us', 'О нас'],
    support_info: ['Support', 'Поддержка'],
    support_call_text: ['Phone and WhatsApp', 'Телефон и WhatsApp'],
    support_faq_text: ['Frequently asked questions', 'Частые вопросы'],
    support_find_text: ['How to find us', 'Как нас найти'],
};

const languageNames: Record<BotLocale, string> = {
    ru: 'Русский',
    en: 'English',
    ua: 'Українська',
};

const { locale, t } = useLocale();
const tr = (english: string, russian: string) =>
    locale.value === 'ru' ? russian : english;
const lang = ref<BotLocale>(locale.value);
const message = ref<MessageKey>('welcome_new');
const previewMode = ref<'draft' | 'published'>('draft');
const notice = ref<'saved' | 'published' | null>(null);
const editor = ref<HTMLTextAreaElement>();
const sampleNames = { ru: 'Анна', en: 'Alex', ua: 'Олена' };
const linkPattern = /<a href="(https:\/\/[^"\s]+)">([^<]+)<\/a>/g;
const plainLinkPattern = /https:\/\/[^\s<>()"']+/g;
const interactive =
    'transition-colors duration-[350ms] ease-out motion-reduce:transition-none';

function messageLabel(key: MessageKey) {
    return tr(...labels[key]);
}

function editableDefault(language: BotLocale, key: MessageKey) {
    return props.defaults[language][key].replace(linkPattern, '$2 ($1)');
}

function normalized(texts: BotTexts): BotTexts {
    const result: BotTexts = {};

    for (const language of props.locales) {
        for (const key of props.messageKeys) {
            const text = texts[language]?.[key]?.trim();

            if (text && text !== editableDefault(language, key)) {
                (result[language] ??= {})[key] = text;
            }
        }
    }

    return result;
}

const saved = ref(normalized(props.draft));
const form = useForm({
    expected_revision: props.revision,
    messages: normalized(props.draft),
});
const publication = useForm({ expected_revision: props.revision });
const dirty = computed(
    () =>
        JSON.stringify(normalized(form.messages)) !==
        JSON.stringify(saved.value),
);
const unpublished = computed(
    () =>
        JSON.stringify(saved.value) !==
        JSON.stringify(normalized(props.published)),
);
const processing = computed(() => form.processing || publication.processing);
const errors = computed(
    () => ({ ...form.errors, ...publication.errors }) as Record<string, string>,
);
const fieldError = computed(
    () => errors.value['messages.' + lang.value + '.' + message.value],
);
const otherError = computed(
    () =>
        errors.value.messages ||
        Object.entries(errors.value).find(
            ([key]) =>
                key !== 'revision' &&
                key !== 'messages.' + lang.value + '.' + message.value,
        )?.[1],
);
const isGreeting = computed(() => props.greetings.includes(message.value));
const termsHint = computed(() =>
    tr(
        'Keep the <b>, <i> and <blockquote expandable> tags paired. Sections expand in Telegram.',
        'Сохраняйте парные теги <b>, <i> и <blockquote expandable>. Разделы раскрываются в Telegram.',
    ),
);
const value = computed(
    () =>
        form.messages[lang.value]?.[message.value] ??
        editableDefault(lang.value, message.value),
);
const selectedOverride = computed(
    () => normalized(form.messages)[lang.value]?.[message.value],
);
const measuredLength = computed(() => {
    const source =
        selectedOverride.value ??
        props.defaults[lang.value][message.value].replace(linkPattern, '$2');
    const expanded = isGreeting.value
        ? source.replaceAll('{name}', '😀'.repeat(props.nameLimit))
        : source;

    return message.value === 'conditions_info'
        ? (renderTelegramTerms(expanded)?.plain ?? expanded).length
        : expanded.length;
});
const termsWillChange = computed(() =>
    props.locales.some(
        (language) =>
            saved.value[language]?.conditions_info !==
            props.published[language]?.conditions_info,
    ),
);

const previewSource = computed(() => {
    const override =
        previewMode.value === 'draft'
            ? selectedOverride.value
            : props.published[lang.value]?.[message.value];
    const source = override ?? props.defaults[lang.value][message.value];

    return isGreeting.value
        ? source.replaceAll('{name}', sampleNames[lang.value])
        : source;
});
const termsPreview = computed(() =>
    message.value === 'conditions_info'
        ? renderTelegramTerms(previewSource.value)
        : null,
);
const previewParts = computed(() => {
    const override =
        previewMode.value === 'draft'
            ? selectedOverride.value
            : props.published[lang.value]?.[message.value];
    const text = previewSource.value;
    const parts: { text: string; link?: boolean }[] = [];
    let index = 0;

    for (const match of text.matchAll(
        override === undefined ? linkPattern : plainLinkPattern,
    )) {
        parts.push({ text: text.slice(index, match.index) });
        parts.push({ text: match[2] ?? match[0], link: true });
        index = match.index + match[0].length;
    }

    parts.push({ text: text.slice(index) });

    return parts;
});

function write(text: string | null) {
    const fields = { ...form.messages[lang.value] };

    if (text === null) {
        delete fields[message.value];
    } else {
        fields[message.value] = text;
    }

    form.messages[lang.value] = fields;
    notice.value = null;
}

function sync() {
    saved.value = normalized(props.draft);
    form.messages = normalized(props.draft);
    form.expected_revision = props.revision;
    publication.expected_revision = props.revision;
    form.clearErrors();
    publication.clearErrors();
}

function focusFirstError() {
    for (const language of props.locales) {
        for (const key of props.messageKeys) {
            if (errors.value['messages.' + language + '.' + key]) {
                lang.value = language;
                message.value = key;
                editor.value?.focus();

                return;
            }
        }
    }
}

function save() {
    form.transform((data) => ({
        ...data,
        messages: normalized(data.messages),
    })).patch(props.actions.draft, {
        preserveScroll: true,
        onSuccess: () => {
            sync();
            notice.value = 'saved';
        },
        onError: focusFirstError,
    });
}

function publish() {
    publication.post(props.actions.publish, {
        preserveScroll: true,
        onSuccess: () => {
            sync();
            notice.value = 'published';
            previewMode.value = 'published';
        },
        onError: focusFirstError,
    });
}
</script>

<template>
    <Head :title="t('Bot texts')" />
    <CmsLeaveGuard :dirty="dirty" />

    <section class="mx-auto w-full max-w-7xl space-y-6 px-4 py-6 md:px-6">
        <header class="flex flex-wrap items-start justify-between gap-4">
            <div class="space-y-1">
                <h1 class="text-xl font-semibold tracking-tight">
                    {{ t('Bot texts') }}
                </h1>
                <p class="max-w-xl text-sm text-muted-foreground">
                    {{
                        tr(
                            'Edit the messages customers see in Telegram. Save a draft, then publish it when it is ready.',
                            'Измените сообщения для клиентов в Telegram. Сохраните черновик, затем опубликуйте его.',
                        )
                    }}
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <Button
                    type="button"
                    variant="outline"
                    :class="interactive"
                    :disabled="processing || !dirty || Boolean(errors.revision)"
                    @click="save"
                >
                    {{ tr('Save draft', 'Сохранить черновик') }}
                </Button>
                <Button
                    type="button"
                    :class="interactive"
                    :disabled="
                        processing ||
                        dirty ||
                        !unpublished ||
                        Boolean(errors.revision)
                    "
                    @click="publish"
                >
                    {{ tr('Publish texts', 'Опубликовать тексты') }}
                </Button>
            </div>
        </header>

        <div class="space-y-2 border-b pb-4 text-sm">
            <p role="status" class="text-muted-foreground">
                <template v-if="notice === 'published'">{{
                    tr('Texts published.', 'Тексты опубликованы.')
                }}</template>
                <template v-else-if="notice === 'saved'">{{
                    tr(
                        'Draft saved. Publish it to update the bot.',
                        'Черновик сохранён. Опубликуйте его, чтобы обновить бота.',
                    )
                }}</template>
                <template v-else-if="dirty">{{
                    tr('Unsaved changes', 'Есть несохранённые изменения')
                }}</template>
                <template v-else-if="unpublished">{{
                    tr(
                        'The saved draft is ready to publish.',
                        'Сохранённый черновик можно опубликовать.',
                    )
                }}</template>
                <template v-else-if="Object.keys(published).length">{{
                    tr(
                        'The bot uses the published texts.',
                        'Бот использует опубликованные тексты.',
                    )
                }}</template>
                <template v-else>{{
                    tr(
                        'The bot uses the original texts.',
                        'Бот использует исходные тексты.',
                    )
                }}</template>
            </p>
            <p v-if="termsWillChange && !dirty" class="text-muted-foreground">
                {{
                    tr(
                        'Customers who accepted a different version will need to review and accept these rental terms.',
                        'Клиентам, которые приняли другую версию, нужно будет ознакомиться с этими условиями аренды и принять их.',
                    )
                }}
            </p>
            <div v-if="errors.revision" role="alert" class="space-y-2">
                <InputError :message="errors.revision" />
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    :class="interactive"
                    @click="sync"
                >
                    {{
                        tr(
                            'Load latest and discard edits',
                            'Загрузить последнюю версию и сбросить правки',
                        )
                    }}
                </Button>
            </div>
            <InputError v-else-if="otherError" :message="otherError" />
        </div>

        <div class="grid items-start gap-5 lg:grid-cols-[13rem_minmax(0,1fr)]">
            <div
                class="flex flex-wrap gap-1 lg:flex-col"
                role="group"
                :aria-label="tr('Message', 'Сообщение')"
            >
                <Button
                    v-for="key in messageKeys"
                    :key="key"
                    type="button"
                    variant="ghost"
                    :class="[
                        interactive,
                        'justify-start',
                        key === message && 'bg-muted font-semibold',
                    ]"
                    :aria-pressed="message === key"
                    @click="message = key"
                >
                    {{ messageLabel(key) }}
                </Button>
            </div>
            <div class="min-w-0 space-y-4">
                <div
                    class="flex flex-wrap gap-1"
                    role="group"
                    :aria-label="tr('Message language', 'Язык сообщения')"
                >
                    <Button
                        v-for="language in locales"
                        :key="language"
                        type="button"
                        size="sm"
                        :variant="lang === language ? 'secondary' : 'ghost'"
                        :class="interactive"
                        :aria-pressed="lang === language"
                        @click="lang = language"
                    >
                        <Check
                            v-if="lang === language"
                            class="size-3.5"
                            aria-hidden="true"
                        />
                        {{ languageNames[language] }}
                    </Button>
                </div>
                <div class="grid min-w-0 items-start gap-4 xl:grid-cols-2">
                    <div
                        class="min-w-0 space-y-3 rounded-xl border bg-card p-4"
                    >
                        <div
                            class="flex flex-wrap items-center justify-between gap-2"
                        >
                            <label for="bot-text" class="font-semibold">{{
                                messageLabel(message)
                            }}</label>
                            <Button
                                type="button"
                                size="sm"
                                variant="ghost"
                                :class="interactive"
                                :disabled="
                                    processing ||
                                    value === editableDefault(lang, message)
                                "
                                @click="write(null)"
                            >
                                <RotateCcw class="size-4" aria-hidden="true" />
                                {{
                                    tr(
                                        'Reset to original',
                                        'Вернуть исходный текст',
                                    )
                                }}
                            </Button>
                        </div>
                        <textarea
                            id="bot-text"
                            ref="editor"
                            rows="12"
                            :lang="lang === 'ua' ? 'uk' : lang"
                            :value="value"
                            :disabled="processing"
                            :aria-invalid="
                                Boolean(fieldError) ||
                                measuredLength > textLimit
                            "
                            aria-describedby="bot-text-hint bot-text-limit bot-text-error"
                            :class="[
                                interactive,
                                'min-h-40 w-full resize-y rounded-md border bg-background p-3 text-sm leading-relaxed focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring/30 focus-visible:outline-none',
                            ]"
                            @input="
                                write(
                                    ($event.target as HTMLTextAreaElement)
                                        .value,
                                )
                            "
                        />
                        <div
                            class="flex flex-wrap justify-between gap-2 text-xs text-muted-foreground"
                        >
                            <p id="bot-text-hint" class="max-w-prose">
                                {{
                                    isGreeting
                                        ? tr(
                                              'Use {name} to insert the customer’s name.',
                                              'Добавьте {name}, чтобы подставить имя клиента.',
                                          )
                                        : message === 'conditions_info'
                                          ? termsHint
                                          : tr(
                                                'Use plain text. You can paste links starting with https://.',
                                                'Введите обычный текст. Можно вставить ссылки, начинающиеся с https://.',
                                            )
                                }}
                            </p>
                            <p
                                id="bot-text-limit"
                                :class="{
                                    'text-destructive':
                                        measuredLength > textLimit,
                                }"
                            >
                                {{ measuredLength }} / {{ textLimit }}
                            </p>
                        </div>
                        <InputError id="bot-text-error" :message="fieldError" />
                    </div>
                    <section
                        class="min-w-0 space-y-3 rounded-xl border bg-muted/40 p-4"
                        :aria-label="
                            tr('Telegram preview', 'Предпросмотр в Telegram')
                        "
                    >
                        <div
                            class="flex flex-wrap gap-1"
                            role="group"
                            :aria-label="
                                tr('Preview version', 'Версия для просмотра')
                            "
                        >
                            <Button
                                type="button"
                                size="sm"
                                :variant="
                                    previewMode === 'draft'
                                        ? 'secondary'
                                        : 'ghost'
                                "
                                :aria-pressed="previewMode === 'draft'"
                                :class="interactive"
                                @click="previewMode = 'draft'"
                            >
                                {{
                                    tr(
                                        'Draft preview',
                                        'Предпросмотр черновика',
                                    )
                                }}
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                :variant="
                                    previewMode === 'published'
                                        ? 'secondary'
                                        : 'ghost'
                                "
                                :aria-pressed="previewMode === 'published'"
                                :class="interactive"
                                @click="previewMode = 'published'"
                            >
                                {{
                                    tr(
                                        'Published preview',
                                        'Опубликованный текст',
                                    )
                                }}
                            </Button>
                        </div>
                        <div
                            v-if="termsPreview"
                            class="rounded-xl rounded-tl-sm border bg-card p-3 text-sm leading-relaxed [overflow-wrap:anywhere] whitespace-pre-wrap [&_blockquote]:my-2 [&_blockquote]:border-l-2 [&_blockquote]:pl-3"
                            :lang="lang === 'ua' ? 'uk' : lang"
                            v-html="termsPreview.html"
                        />
                        <p
                            v-else
                            class="rounded-xl rounded-tl-sm border bg-card p-3 text-sm leading-relaxed [overflow-wrap:anywhere] whitespace-pre-wrap"
                            :lang="lang === 'ua' ? 'uk' : lang"
                        >
                            <template
                                v-for="(part, index) in previewParts"
                                :key="index"
                                ><span
                                    v-if="part.link"
                                    class="text-primary underline"
                                    >{{ part.text }}</span
                                ><template v-else>{{
                                    part.text
                                }}</template></template
                            >
                        </p>
                    </section>
                </div>
            </div>
        </div>
    </section>
</template>
