<?php

namespace App\Http\Requests\Settings;

use App\Domain\Integrations\Bot\Services\BotTextContent;
use Illuminate\Foundation\Http\FormRequest;

class UpdateBotTextsRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $locale = $this->cookie('admin_locale');
        if (in_array($locale, ['en', 'ru'], true)) {
            app()->setLocale($locale);
        }
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $rules = ['expected_revision' => ['required', 'integer', 'min:0', 'max:9007199254740990']];
        if ($this->routeIs('bot-texts.draft')) {
            $rules['messages'] = ['present', 'array:'.implode(',', BotTextContent::LOCALES)];
            foreach (BotTextContent::LOCALES as $locale) {
                $rules["messages.{$locale}"] = ['sometimes', 'array:'.implode(',', BotTextContent::KEYS)];
                $rules["messages.{$locale}.*"] = ['nullable', 'string', 'max:'.BotTextContent::TEXT_LIMIT];
            }
        }

        return $rules;
    }
}
