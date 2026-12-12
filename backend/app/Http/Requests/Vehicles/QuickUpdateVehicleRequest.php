<?php

namespace App\Http\Requests\Vehicles;

use App\Models\Vehicle;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Inline edit of one Fleet row. Fields left out of the request keep their saved values.
 */
class QuickUpdateVehicleRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $vehicle = $this->route('vehicle');
        $vehicleId = $vehicle instanceof Vehicle ? $vehicle->id : null;

        return [
            'name' => ['required', 'string', 'max:255'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'inventory_code' => ['sometimes', 'nullable', 'string', 'max:100', Rule::unique('vehicles', 'inventory_code')->ignore($vehicleId)],
            'year' => ['sometimes', 'nullable', 'integer', 'between:1900,2200'],
            'brand' => ['sometimes', 'nullable', 'string', 'max:100'],
            'model' => ['sometimes', 'nullable', 'string', 'max:100'],
            'engine_cc' => ['sometimes', 'nullable', 'integer', 'between:1,10000'],
            'color' => ['sometimes', 'nullable', 'string', 'max:100'],
            'abs' => ['sometimes', 'nullable', 'boolean'],
            'seats' => ['sometimes', 'nullable', 'integer', 'between:1,100'],
            'transmission' => ['sometimes', 'nullable', Rule::in(['automatic', 'manual', 'semi_automatic'])],
            'trim' => ['sometimes', 'nullable', 'string', 'max:20'],
            'is_active' => ['sometimes', 'boolean'],
            'is_visible_for_booking' => ['sometimes', 'boolean'],
        ];
    }
}
