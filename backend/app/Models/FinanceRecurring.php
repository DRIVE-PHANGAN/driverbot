<?php

namespace App\Models;

use App\Domain\Finance\Enums\FinanceCategory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A monthly repeat, e.g. an instalment: on its day of every month it adds one entry to a row.
 *
 * @property int $id
 * @property int $finance_asset_id
 * @property FinanceCategory $category
 * @property int $amount_thb
 * @property int $day_of_month
 * @property string $starts_on
 * @property string|null $ends_on
 * @property string|null $note
 * @property int|null $created_by_admin_id
 */
#[Fillable(['finance_asset_id', 'category', 'amount_thb', 'day_of_month', 'starts_on', 'ends_on', 'note', 'created_by_admin_id'])]
class FinanceRecurring extends Model
{
    protected $table = 'finance_recurring';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'category' => FinanceCategory::class,
            'amount_thb' => 'integer',
            'day_of_month' => 'integer',
            'finance_asset_id' => 'integer',
        ];
    }

    /** @return BelongsTo<FinanceAsset, $this> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(FinanceAsset::class, 'finance_asset_id');
    }

    /** @return HasMany<FinanceEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(FinanceEntry::class, 'recurring_id');
    }
}
