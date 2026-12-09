<?php

namespace App\Http\Requests\Vehicles;

use Illuminate\Foundation\Http\FormRequest;

class ReorderFleetRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:2', 'max:500'],
            'ids.*' => ['required', 'integer', 'distinct', 'exists:vehicles,id'],
        ];
    }
}
