<?php

namespace App\Http\Requests\Bookings;

use Illuminate\Foundation\Http\FormRequest;

class SwapBookingVehicleRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'vehicle_id' => ['required', 'integer', 'min:1'],
            'swap_on' => ['required', 'date_format:Y-m-d'],
            'swap_time' => ['required', 'date_format:H:i'],
        ];
    }
}
