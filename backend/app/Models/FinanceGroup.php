<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property bool $in_owner_balance
 * @property int $owner_share_percent
 * @property string|null $color
 * @property int $sort_order
 */
#[Fillable(['name', 'in_owner_balance', 'owner_share_percent', 'color', 'sort_order'])]
class FinanceGroup extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['in_owner_balance' => 'boolean', 'owner_share_percent' => 'integer', 'sort_order' => 'integer'];
    }

    /** @return HasMany<FinanceAsset, $this> */
    public function assets(): HasMany
    {
        return $this->hasMany(FinanceAsset::class);
    }
}
