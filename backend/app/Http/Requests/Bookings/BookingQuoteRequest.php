<?php

namespace App\Http\Requests\Bookings;

use App\Http\Requests\Concerns\ValidatesRentalTimeRange;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class BookingQuoteRequest extends FormRequest
{
    use ValidatesRentalTimeRange;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'vehicle_id' => [Rule::requiredIf($this->routeIs('bookings.quote')), 'nullable', 'integer', 'exists:vehicles,id'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'pickup_time' => ['nullable', 'date_format:H:i'],
            'return_time' => ['nullable', 'date_format:H:i'],
            // An already issued rental (historical entry) is saved against real
            // returns too, so the quote must check the same way.
            'entry_mode' => ['nullable', Rule::in(['standard', 'historical'])],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->validateRentalTimeRange($validator, $this->input('starts_on'),
            $this->input('ends_on'), $this->input('pickup_time'), $this->input('return_time'), 'return_time')];
    }
}
