<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One odometer reading of a fleet vehicle on a date.
 *
 * @property int $id
 * @property int $vehicle_id
 * @property string $read_on
 * @property int $odometer_km
 * @property string|null $note
 * @property int|null $created_by_admin_id
 */
#[Fillable(['vehicle_id', 'read_on', 'odometer_km', 'note', 'created_by_admin_id'])]
class VehicleMileageReading extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['vehicle_id' => 'integer', 'odometer_km' => 'integer'];
    }
}
