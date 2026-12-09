<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $vehicle_id
 * @property int|null $purchase_price_thb
 * @property string|null $purchased_on
 */
#[Fillable(['vehicle_id', 'purchase_price_thb', 'purchased_on'])]
class VehicleFinanceProfile extends Model {}
