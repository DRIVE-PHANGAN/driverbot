<?php

namespace App\Http\Requests\Bookings;

use Illuminate\Foundation\Http\FormRequest;

class UpdateBookingReturnTimeRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'returned_on' => ['required', 'date_format:Y-m-d'],
            'returned_time' => ['required', 'date_format:H:i'],
        ];
    }
}
