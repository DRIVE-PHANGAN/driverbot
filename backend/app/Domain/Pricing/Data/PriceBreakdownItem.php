<?php

namespace App\Domain\Pricing\Data;

use App\Domain\Pricing\Enums\PricingTier;

final readonly class PriceBreakdownItem
{
    /** @param array<string, mixed>|null $calculation Immutable metadata for new calendar quotes only. */
    public function __construct(
        public string $season,
        public int $days,
        public PricingTier $tier,
        public int $packageTotal,
        public int $anchorDays,
        public string $dailyRate,
        public string $subtotal,
        public ?array $calculation = null,
    ) {}

    /** @return array<string, int|string|array<string, mixed>> */
    public function toArray(): array
    {
        return [
            'season' => $this->season,
            'days' => $this->days,
            'tier' => $this->tier->value,
            'package_total' => $this->packageTotal,
            'anchor_days' => $this->anchorDays,
            'daily_rate' => $this->dailyRate,
            'subtotal' => $this->subtotal,
            ...($this->calculation === null ? [] : ['calculation' => $this->calculation]),
        ];
    }
}
