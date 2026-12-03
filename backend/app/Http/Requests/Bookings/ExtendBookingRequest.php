<?php

namespace App\Http\Requests\Bookings;

use Illuminate\Foundation\Http\FormRequest;

class ExtendBookingRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['idempotency_key' => ['required', 'uuid'], 'expected_state' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'expected_price_snapshot_id' => ['required', 'integer', 'min:1'], 'expected_price_snapshot_version' => ['required', 'integer', 'min:1'],
            'ends_on' => ['required', 'date_format:Y-m-d'], 'return_time' => ['nullable', 'date_format:H:i'],
            'surcharge' => ['required', 'integer', 'min:0', 'max:99999999'], 'reason' => ['required', 'string', 'max:1000']];
    }
}
