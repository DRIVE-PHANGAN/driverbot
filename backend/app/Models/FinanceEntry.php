<?php

namespace App\Models;

use App\Domain\Finance\Enums\FinanceCategory;
use App\Domain\Finance\Enums\FinanceDirection;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One amount in one cell of a finance sheet.
 *
 * @property int $id
 * @property int $finance_asset_id
 * @property string $entry_on
 * @property FinanceDirection $direction
 * @property FinanceCategory $category
 * @property int $amount_thb
 * @property int|null $odometer_km
 * @property string|null $note
 * @property string $source
 * @property int|null $recurring_id
 * @property int|null $created_by_admin_id
 * @property string|null $maintenance_item Part a service entry was about; see VehicleMaintenanceService::ITEMS.
 */
#[Fillable(['finance_asset_id', 'entry_on', 'direction', 'category', 'amount_thb', 'odometer_km', 'note', 'source', 'recurring_id', 'created_by_admin_id', 'maintenance_item'])]
class FinanceEntry extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'direction' => FinanceDirection::class,
            'category' => FinanceCategory::class,
            'amount_thb' => 'integer',
            'finance_asset_id' => 'integer',
            'recurring_id' => 'integer',
        ];
    }

    /** @return BelongsTo<FinanceAsset, $this> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(FinanceAsset::class, 'finance_asset_id');
    }
}
