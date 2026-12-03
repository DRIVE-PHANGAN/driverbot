<?php

namespace App\Http\Requests\Website;

use App\Domain\Customers\Services\PhoneNumberService;
use App\Domain\Website\GuestBookingService;
use App\Domain\Website\WebsiteValidation;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StoreGuestBookingRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $legacy = $this->legacyReplayData();
        if ($legacy !== null) {
            // This is a read-only replay of an exact, already-created request owned by this session.
            return array_fill_keys(array_keys($legacy), ['present']);
        }

        return [
            'idempotency_key' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:120'],
            'phone_country' => ['bail', 'required', 'string', 'size:2', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! app(PhoneNumberService::class)->supportedCountry($value)) {
                    $fail(__('website.phone_country_invalid', [], (string) $this->route('locale')));
                }
            }],
            'phone' => ['bail', 'required', 'string', 'max:80', $this->phoneRule()],
            'email' => ['nullable', 'string', 'max:190', 'email:rfc'],
            'telegram_username' => ['nullable', 'string', 'max:33', 'regex:/^@?[a-zA-Z][a-zA-Z0-9_]{4,31}$/'],
            'whatsapp' => ['bail', 'nullable', 'string', 'max:80', $this->phoneRule()],
            'preferred_contact_channel' => ['required', Rule::in(['phone', 'email', 'telegram_username', 'whatsapp']), function (string $attribute, mixed $value, Closure $fail): void {
                $contactValue = is_string($value) ? $this->input($value) : null;
                if (! is_string($contactValue) || trim($contactValue) === '') {
                    $fail(__('website.contact_preferred_missing', [], (string) $this->route('locale')));
                }
            }],
            // Moving admission rules run after durable idempotency lookup in the domain.
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after:starts_on', 'before_or_equal:'.now('Asia/Bangkok')->addYears(2)->format('Y-m-d')],
            'terms_accepted' => ['required', 'accepted'],
            'terms_version' => ['required', 'string', Rule::in([(string) config('website.terms_version')])],
            'client_comment' => ['nullable', 'string', 'max:2000'],
            'company' => ['nullable', 'string', 'max:0'],
        ];
    }

    protected function prepareForValidation(): void
    {
        foreach (['name', 'phone', 'phone_country', 'email', 'telegram_username', 'whatsapp', 'preferred_contact_channel', 'contact_value', 'client_comment'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => trim($this->input($field))]);
            }
        }
        if (is_string($this->input('phone_country'))) {
            $this->merge(['phone_country' => strtoupper($this->input('phone_country'))]);
        }
    }

    /** @return array<string, mixed>|null */
    private function legacyReplayData(): ?array
    {
        foreach (['phone', 'phone_country', 'email', 'telegram_username', 'whatsapp', 'preferred_contact_channel'] as $field) {
            if ($this->exists($field)) {
                return null;
            }
        }
        $owner = $this->session()->get('website_owner');
        $key = $this->input('idempotency_key');
        if (! is_string($owner) || $owner === '' || ! is_string($key) || ! Str::isUuid($key)
            || ! is_string($this->input('contact_channel')) || ! is_string($this->input('contact_value'))
            || ! in_array($this->input('company'), [null, ''], true)) {
            return null;
        }
        $data = $this->only(['idempotency_key', 'name', 'contact_channel', 'contact_value', 'starts_on', 'ends_on', 'terms_accepted', 'terms_version', 'client_comment', 'company']);
        foreach ($data as $value) {
            if (is_array($value) || is_object($value) || (is_string($value) && ! mb_check_encoding($value, 'UTF-8'))) {
                return null;
            }
        }
        $vehicleId = (int) $this->route('vehicle');
        $exists = DB::table('website_booking_requests')->where('owner_hash', hash('sha256', $owner))
            ->where('idempotency_key', $key)->where('payload_hash', GuestBookingService::payloadHash($vehicleId, $data))
            ->whereNotNull('booking_id')->exists();

        return $exists ? $data : null;
    }

    private function phoneRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $country = $this->input('phone_country');
            if (! is_string($value) || ! is_string($country) || app(PhoneNumberService::class)->normalize($value, $country) === null) {
                $fail(__('website.phone_invalid', [], (string) $this->route('locale')));
            }
        };
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return WebsiteValidation::messages((string) $this->route('locale'));
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return WebsiteValidation::attributes((string) $this->route('locale'));
    }
}
