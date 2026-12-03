<?php

namespace App\Domain\Integrations\Bot\Services;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use App\Domain\Shared\Services\AdminAuditService;
use App\Models\BotTextSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BotTextContent
{
    public const LOCALES = ['ru', 'en', 'ua'];

    public const KEYS = [
        'welcome_new', 'welcome_back', 'menu_title', 'conditions_info', 'about_info',
        'support_info', 'support_call_text', 'support_faq_text', 'support_find_text',
    ];

    public const GREETINGS = ['welcome_new', 'welcome_back'];

    public const TEXT_LIMIT = 4096;

    public const NAME_LIMIT = 120;

    public function __construct(
        private readonly AdminCapabilityAuthorizer $authorization,
        private readonly AdminAuditService $audit,
    ) {}

    public function settings(): BotTextSetting
    {
        return BotTextSetting::query()->findOrFail(1);
    }

    /** @return array<string, array<string, string>> */
    public function defaults(): array
    {
        // This editor snapshot is checked against all three bot dictionaries by the bot tests.
        return json_decode((string) file_get_contents(resource_path('bot-text-defaults.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    public static function editableDefault(string $text): string
    {
        return preg_replace('~<a href="(https://[^"]+)">([^<]+)</a>~u', '$2 ($1)', $text) ?? $text;
    }

    /** @param array<string, array<string, string>> $published */
    public function termsVersion(array $published): string
    {
        $base = (string) config('business.terms_version');
        $overrides = [];
        foreach (self::LOCALES as $locale) {
            if (isset($published[$locale]['conditions_info'])) {
                $overrides[$locale] = $published[$locale]['conditions_info'];
            }
        }

        return $overrides === [] ? $base : hash('sha256', json_encode([$base, $overrides], JSON_THROW_ON_ERROR));
    }

    public function currentTermsVersion(bool $lock = false): string
    {
        $query = BotTextSetting::query();
        if ($lock) {
            $query->sharedLock();
        }

        return $this->termsVersion($query->findOrFail(1)->published_content);
    }

    /** @param array<string, array<string, string|null>> $draft */
    public function saveDraft(User $actor, int $expected, array $draft): void
    {
        $this->mutate($actor, $expected, $this->normalize($draft));
    }

    public function publish(User $actor, int $expected): void
    {
        $this->mutate($actor, $expected, null);
    }

    /** @param array<string, array<string, string>>|null $content */
    private function mutate(User $actor, int $expected, ?array $content): void
    {
        DB::transaction(function () use ($actor, $expected, $content): void {
            abort_unless($this->authorization->allows($actor->id, 'manage'), 403);
            $settings = BotTextSetting::query()->lockForUpdate()->findOrFail(1);
            if ($settings->revision !== $expected) {
                throw ValidationException::withMessages(['revision' => __('bot_texts.conflict')]);
            }

            $publishing = $content === null;
            $field = $publishing ? 'published_content' : 'draft_content';
            $before = $settings->{$field};
            $after = $publishing ? $this->normalize($settings->draft_content) : $content;
            if ($before === $after) {
                return;
            }

            $settings->forceFill([$field => $after, 'revision' => $expected + 1]);
            if ($publishing) {
                $settings->published_at = now();
            }
            $settings->save();

            $previous = [];
            $next = [];
            foreach (self::LOCALES as $locale) {
                foreach (self::KEYS as $key) {
                    $old = $before[$locale][$key] ?? null;
                    $new = $after[$locale][$key] ?? null;
                    if ($old !== $new) {
                        $previous[$locale][$key] = $old;
                        $next[$locale][$key] = $new;
                    }
                }
            }
            $this->audit->record(
                $actor,
                $settings,
                $publishing ? 'bot_texts.published' : 'bot_texts.draft_saved',
                ['revision' => $expected, 'messages' => $previous],
                ['revision' => $settings->revision, 'messages' => $next],
            );
        }, 3);
    }

    /**
     * @param  array<string, array<string, string|null>>  $draft
     * @return array<string, array<string, string>>
     */
    private function normalize(array $draft): array
    {
        $defaults = $this->defaults();
        $messages = [];
        $errors = [];
        foreach (self::LOCALES as $locale) {
            foreach (self::KEYS as $key) {
                $text = $draft[$locale][$key] ?? null;
                if ($text === null) {
                    continue;
                }
                $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
                if ($text === '' || $text === self::editableDefault($defaults[$locale][$key])) {
                    continue;
                }
                $field = "messages.{$locale}.{$key}";
                $greeting = in_array($key, self::GREETINGS, true);
                $tokensRemoved = $greeting ? str_replace('{name}', '', $text) : $text;
                $rendered = $greeting ? str_replace('{name}', str_repeat('😀', self::NAME_LIMIT), $text) : $text;
                if ($key === 'conditions_info') {
                    $rendered = TelegramTermsText::plain($rendered);
                }

                if ($rendered === null || trim($rendered) === '') {
                    $errors[$field] = __('bot_texts.invalid_terms_format');
                } elseif (preg_match('/[{}]/u', $tokensRemoved)) {
                    $errors[$field] = __($greeting ? 'bot_texts.name_variable' : 'bot_texts.no_variables');
                } elseif (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $rendered)) {
                    $errors[$field] = __('bot_texts.invalid_characters');
                } elseif (strlen(mb_convert_encoding($rendered, 'UTF-16LE', 'UTF-8')) / 2 > self::TEXT_LIMIT) {
                    $errors[$field] = __('bot_texts.too_long');
                } else {
                    $messages[$locale][$key] = $text;
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $messages;
    }
}
