<?php

namespace App\Http\Requests\Bookings;

use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Http\Requests\Concerns\ValidatesRentalTimeRange;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreManualBookingRequest extends FormRequest
{
    use ValidatesRentalTimeRange;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // link: the customer types their own name and contacts on the confirmation link.
            'customer_mode' => ['required', Rule::in(['existing', 'new', 'link'])],
            'customer_id' => ['nullable', 'required_if:customer_mode,existing', 'integer', 'exists:customers,id'],
            'customer_name' => ['nullable', 'required_if:customer_mode,new', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'telegram_username' => ['nullable', 'string', 'max:64', 'regex:/^@?[A-Za-z0-9_]{5,32}$/'],
            'vehicle_id' => ['required', 'integer', 'exists:vehicles,id'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'pickup_time' => ['nullable', 'date_format:H:i'],
            'return_time' => ['nullable', 'date_format:H:i'],
            'source' => ['required', Rule::in([
                BookingSource::AdminPhone->value,
                BookingSource::AdminWhatsApp->value,
                BookingSource::AdminInstagram->value,
                BookingSource::AdminManual->value,
                BookingSource::Telegram->value,
            ])],
            'initial_status' => ['required', $this->input('customer_mode') === 'link'
                ? Rule::in([BookingStatus::Pending->value])
                : Rule::in([BookingStatus::Pending->value, BookingStatus::Approved->value, BookingStatus::Active->value, BookingStatus::Completed->value])],
            'entry_mode' => ['sometimes', Rule::in(['standard', 'historical'])],
            'historical_reason' => ['nullable', 'required_if:entry_mode,historical', 'string', 'max:1000'],
            'historical_confirmed' => ['required_if:entry_mode,historical', 'boolean', 'accepted_if:entry_mode,historical'],
            'client_comment' => ['nullable', 'string', 'max:2000'],
            'helmets_quantity' => ['nullable', 'integer', 'min:0', 'max:10'],
            'delivery_required' => ['nullable', 'boolean'],
            'delivery_address' => ['nullable', 'string', 'max:2000', 'required_if_accepted:delivery_required'],
            'delivery_start_fee_thb' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'delivery_finish_fee_thb' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'admin_note' => ['nullable', 'string', 'max:5000'],
            'deposit_note' => ['nullable', 'string', 'max:2000'],
            'manual_total' => ['nullable', 'integer', 'min:0', 'max:99999999'],
            'override_reason' => ['nullable', 'required_with:manual_total', 'string', 'max:1000'],
            'rental_policy_override' => ['sometimes', 'boolean'],
            'rental_policy_override_reason' => ['nullable', 'required_if:rental_policy_override,true', 'string', 'max:1000'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->validateRentalTimeRange(
            $validator,
            $this->input('starts_on'),
            $this->input('ends_on'),
            $this->input('pickup_time'),
            $this->input('return_time'),
            'return_time',
        )];
    }
}
