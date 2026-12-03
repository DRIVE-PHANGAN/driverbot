<?php

namespace App\Http\Requests\Website;

use App\Domain\Website\WebsiteValidation;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class PrepareWebsiteContactRequest extends FormRequest
{
    protected function getRedirectUrl(): string
    {
        return route('website.policy', ['locale' => $this->route('locale'), 'policy' => 'contact']);
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        $plain = function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)
                || ($attribute === 'name' && preg_match('/[\r\n\t]/', $value))) {
                $fail(__('website.validation.invalid', ['attribute' => $this->attributes()[$attribute] ?? $attribute], (string) $this->route('locale')));
            }
        };

        return ['name' => ['required', 'string', 'max:120', $plain], 'message' => ['required', 'string', 'max:2000', $plain],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', ...($this->filled('starts_on') ? ['after_or_equal:starts_on'] : [])]];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        $locale = (string) $this->route('locale');

        return [...WebsiteValidation::messages($locale),
            'date_format' => __('website_pages.contact.invalid_dates', [], $locale),
            'after_or_equal' => __('website_pages.contact.invalid_dates', [], $locale)];
    }

    /** @return array<string,string> */
    public function attributes(): array
    {
        return [...WebsiteValidation::attributes((string) $this->route('locale')), 'message' => __('website.contact_draft_message', [], (string) $this->route('locale'))];
    }
}
