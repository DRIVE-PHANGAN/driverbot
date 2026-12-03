<?php

namespace App\Domain\Website;

use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Pricing\Exceptions\PricingException;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Builder;

/** Request-local scan of actual customer quotes, never a second pricing formula. */
class PublicCatalogPriceFilter
{
    public function __construct(private readonly PublicCatalog $catalog, private readonly PublicAvailability $availability) {}

    public static function cents(string $decimal): int
    {
        $parts = explode('.', $decimal, 2);

        return (int) $parts[0] * 100 + (int) str_pad($parts[1] ?? '', 2, '0');
    }

    public static function decimal(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * @param  Builder<Vehicle>  $query
     * @return array{pricing:array<int,array{quote:?array<string,mixed>,catalog_average:?float}>,availability:array<int,bool>,matching_ids:list<int>,range_min:?string,range_max:?string}
     */
    public function evaluate(Builder $query, string $start, string $end, ?string $minimum, ?string $maximum, bool $onlyAvailable): array
    {
        $pricing = [];
        $availability = [];
        $matches = [];
        $rangeMinimum = null;
        $rangeMaximum = null;
        $lower = $minimum === null ? null : self::cents($minimum);
        $upper = $maximum === null ? null : self::cents($maximum);
        $currency = (string) config('business.currency');

        // Do not load fleet photos/presets for the scan. PricingService still
        // obtains its own locked snapshot; no matrix cache or global stale state.
        (clone $query)->setEagerLoads([])->select(['vehicles.id', 'vehicles.category_id'])
            ->withExists(['occupancies as public_busy' => fn (Builder $q) => $this->availability->blocking($q, $start, $end)])
            ->reorder()->chunkById(100, function ($vehicles) use ($start, $end, $lower, $upper, $onlyAvailable, $currency,
                &$pricing, &$availability, &$matches, &$rangeMinimum, &$rangeMaximum): void {
                foreach ($vehicles as $vehicle) {
                    $id = (int) $vehicle->id;
                    $available = ! (bool) $vehicle->getAttribute('public_busy');
                    $quote = null;
                    try {
                        // Busy vehicles can have a rental price, not a booking promise.
                        $quote = $this->catalog->quote($vehicle, $start, $end);
                    } catch (PricingException|BookingException) {
                        // Unquotable is absent, never an invented zero price.
                    }
                    $average = $quote !== null && $quote['currency'] === $currency ? (float) $quote['average_daily'] : null;
                    $cents = $average === null ? null : (int) round($average * 100, 0, PHP_ROUND_HALF_UP);
                    $pricing[$id] = ['quote' => $quote, 'catalog_average' => $average];
                    $availability[$id] = $available;
                    if ($cents !== null && (! $onlyAvailable || $available)) {
                        $rangeMinimum = $rangeMinimum === null ? $cents : min($rangeMinimum, $cents);
                        $rangeMaximum = $rangeMaximum === null ? $cents : max($rangeMaximum, $cents);
                    }
                    if (($lower === null && $upper === null)
                        || ($cents !== null && ($lower === null || $cents >= $lower) && ($upper === null || $cents <= $upper))) {
                        $matches[] = $id;
                    }
                }
            }, 'vehicles.id', 'id');

        return ['pricing' => $pricing, 'availability' => $availability, 'matching_ids' => $matches,
            'range_min' => $rangeMinimum === null ? null : self::decimal($rangeMinimum),
            'range_max' => $rangeMaximum === null ? null : self::decimal($rangeMaximum)];
    }
}
