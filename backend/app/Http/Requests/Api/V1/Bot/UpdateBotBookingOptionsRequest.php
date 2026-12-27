<?php

namespace App\Http\Requests\Api\V1\Bot;

use Illuminate\Foundation\Http\FormRequest;

class UpdateBotBookingOptionsRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'helmets_quantity' => ['required', 'integer', 'between:0,4'],
            'delivery_required' => ['required', 'boolean'],
            'delivery_address' => ['nullable', 'string', 'max:2000', 'required_if_accepted:delivery_required'],
        ];
    }
}
