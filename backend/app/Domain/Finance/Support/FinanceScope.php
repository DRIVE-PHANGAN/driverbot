<?php

namespace App\Domain\Finance\Support;

use App\Models\FinanceAsset;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which sheet rows one administrator may see. Today only finance owners reach the finance
 * area and they see everything; sharing single groups or rows with other administrators
 * (plan, section 9.1) narrows this scope without touching the queries that use it.
 */
final class FinanceScope
{
    /** @param  list<int>|null  $assetIds  null = every row */
    private function __construct(public readonly ?array $assetIds) {}

    public static function everything(): self
    {
        return new self(null);
    }

    /** @param  list<int>  $assetIds */
    public static function only(array $assetIds): self
    {
        return new self(array_values(array_unique(array_map('intval', $assetIds))));
    }

    public function seesEverything(): bool
    {
        return $this->assetIds === null;
    }

    /**
     * @param  Builder<FinanceAsset>  $assets
     * @return Builder<FinanceAsset>
     */
    public function constrain(Builder $assets): Builder
    {
        return $this->assetIds === null ? $assets : $assets->whereIn('finance_assets.id', $this->assetIds);
    }
}
