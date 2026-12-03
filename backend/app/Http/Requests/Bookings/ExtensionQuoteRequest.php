<?php

namespace App\Http\Requests\Bookings;

use Illuminate\Foundation\Http\FormRequest;

class ExtensionQuoteRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['ends_on' => ['required', 'date_format:Y-m-d'], 'return_time' => ['nullable', 'date_format:H:i'],
            'expected_state' => ['nullable', 'string', 'regex:/^[a-f0-9]{64}$/']];
    }
}
