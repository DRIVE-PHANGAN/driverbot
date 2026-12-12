<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $vehicle_id
 * @property string $performed_on
 * @property string $description
 * @property int $cost_thb
 */
#[Fillable(['vehicle_id', 'performed_on', 'description', 'cost_thb', 'created_by_admin_id'])]
class VehicleServiceRecord extends Model {}
