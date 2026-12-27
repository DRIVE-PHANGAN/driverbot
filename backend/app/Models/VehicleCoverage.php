<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An insurance policy, the compulsory insurance or a road tax payment, valid until a date.
 *
 * @property int $id
 * @property int $vehicle_id
 * @property string $kind insurance | compulsory | tax
 * @property string|null $provider
 * @property string|null $policy_number
 * @property string|null $starts_on
 * @property string $valid_until
 * @property int $cost_thb
 * @property string|null $note
 * @property int|null $finance_entry_id
 * @property int|null $created_by_admin_id
 */
#[Fillable(['vehicle_id', 'kind', 'provider', 'policy_number', 'starts_on', 'valid_until', 'cost_thb', 'note', 'finance_entry_id', 'created_by_admin_id'])]
class VehicleCoverage extends Model
{
    public const KINDS = ['insurance', 'compulsory', 'tax'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'vehicle_id' => 'integer',
            'cost_thb' => 'integer',
            'finance_entry_id' => 'integer',
        ];
    }

    /** @return BelongsTo<Vehicle, $this> */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /** @return BelongsTo<FinanceEntry, $this> */
    public function financeEntry(): BelongsTo
    {
        return $this->belongsTo(FinanceEntry::class);
    }
}
