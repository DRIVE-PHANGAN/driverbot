<?php

namespace App\Models;

use App\Domain\Finance\Enums\FinanceAssetKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One row of the owner's finance sheets.
 *
 * @property int $id
 * @property int $finance_group_id
 * @property int|null $vehicle_id
 * @property FinanceAssetKind $kind
 * @property string $label
 * @property string|null $fleet_number
 * @property string|null $row_color
 * @property int|null $purchase_price_thb
 * @property string|null $purchased_on
 * @property int|null $appraised_value_thb
 * @property string|null $sold_on
 * @property int|null $sold_price_thb
 * @property int $sort_order
 */
#[Fillable(['finance_group_id', 'vehicle_id', 'kind', 'label', 'fleet_number', 'row_color', 'purchase_price_thb', 'purchased_on', 'appraised_value_thb', 'sold_on', 'sold_price_thb', 'sort_order'])]
class FinanceAsset extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['kind' => FinanceAssetKind::class, 'sort_order' => 'integer', 'finance_group_id' => 'integer'];
    }

    /** @return BelongsTo<FinanceGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(FinanceGroup::class, 'finance_group_id');
    }

    /** @return BelongsTo<Vehicle, $this> */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /** @return HasMany<FinanceEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(FinanceEntry::class);
    }

    /** @return HasMany<FinanceRecurring, $this> */
    public function recurring(): HasMany
    {
        return $this->hasMany(FinanceRecurring::class);
    }
}
