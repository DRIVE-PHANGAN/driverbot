<?php

namespace App\Domain\Pricing\Services;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use App\Domain\Bookings\Services\CustomerRentalPolicy;
use App\Domain\Pricing\Data\PriceBreakdownItem;
use App\Domain\Pricing\Data\PriceQuote;
use App\Domain\Pricing\Enums\PricingTier;
use App\Domain\Pricing\Exceptions\PricingException;
use App\Domain\Pricing\ValueObjects\RentalPeriod;
use App\Models\RentalPolicy;
use App\Models\Vehicle;
use App\Models\VehiclePriceTier;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/** @phpstan-import-type CalendarState from PricingCalendarAuthority */
class PricingService
{
    public function quoteCustomer(Vehicle $vehicle, RentalPeriod $period, ?string $pickupTime = null, ?string $returnTime = null): PriceQuote
    {
        app(CustomerRentalPolicy::class)->assertAllowed($vehicle, $period, $pickupTime, $returnTime);

        return $this->quote($vehicle, $period);
    }

    /** Price calculation is also used for historical records; admission is quoteCustomer(). */
    public function quote(Vehicle $vehicle, RentalPeriod $period, bool $requireBookable = true): PriceQuote
    {
        return DB::transaction(function () use ($vehicle, $period, $requireBookable): PriceQuote {
            // Every matrix writer locks the vehicle before changing settings
            // or prices. Never read its preset here: writers lock preset first,
            // so acquiring one after this vehicle would invert their order.
            $snapshot = Vehicle::query()->whereKey($vehicle->getKey())->sharedLock()->firstOrFail();

            return $this->quoteSnapshot($snapshot, $period, $requireBookable, true);
        });
    }

    /**
     * Display-only tariff for public listings, such as the 1-day price on a
     * catalog card. It skips the minimum rental duration and must never be
     * used to admit or price a booking: use quoteCustomer() for that.
     */
    public function quoteDisplayTariff(Vehicle $vehicle, RentalPeriod $period): PriceQuote
    {
        return DB::transaction(function () use ($vehicle, $period): PriceQuote {
            $snapshot = Vehicle::query()->whereKey($vehicle->getKey())->sharedLock()->firstOrFail();

            return $this->quoteSnapshot($snapshot, $period, true, false);
        });
    }

    /** Full-admin calculations may describe an exception or an existing historical period. */
    public function quoteForPolicyOverride(Vehicle $vehicle, RentalPeriod $period, int $adminId): PriceQuote
    {
        return DB::transaction(function () use ($vehicle, $period, $adminId): PriceQuote {
            app(AdminCapabilityAuthorizer::class)->assert($adminId, 'quote_for_admin');
            $snapshot = Vehicle::query()->whereKey($vehicle->getKey())->sharedLock()->firstOrFail();

            return $this->quoteSnapshot($snapshot, $period, false, false);
        });
    }

    private function quoteSnapshot(Vehicle $vehicle, RentalPeriod $period, bool $requireBookable, bool $enforceMinimum): PriceQuote
    {
        if ($vehicle->archived_at !== null || ! $vehicle->is_active || ($requireBookable && ! $vehicle->is_visible_for_booking)) {
            throw new PricingException('vehicle_hidden', 'Vehicle is not available for booking.', [
                'vehicle_id' => $vehicle->id,
            ]);
        }

        $policy = RentalPolicy::query()->find(1);
        $minimumDays = $policy?->minimumFor($vehicle->category_id === null ? null : (int) $vehicle->category_id) ?? 1;
        if ($enforceMinimum && $period->totalDays() < $minimumDays) {
            throw new PricingException('minimum_rental_days', "Minimum rental duration is {$minimumDays} days.", [
                'minimum_days' => $minimumDays,
                'total_days' => $period->totalDays(),
            ]);
        }

        $authority = app(PricingCalendarAuthority::class);
        $calendar = $authority->snapshot();
        if ($vehicle->calculation_settings !== null) {
            return $this->calculatorQuote($vehicle, $period, $calendar);
        }

        $tier = PricingTier::forDuration($period->totalDays());
        $seasonByMonth = array_combine(range(1, 12), $calendar['months']);
        $daysBySeason = [];

        foreach ($period->dates() as $date) {
            $month = (int) $date->format('n');
            $season = $seasonByMonth[$month] ?? null;

            if ($season === null) {
                throw new PricingException('season_not_found', 'No active pricing season exists for rental date.', [
                    'date' => $date->format('Y-m-d'),
                    'month' => $month,
                ]);
            }

            $daysBySeason[$season] = ($daysBySeason[$season] ?? 0) + 1;
        }

        $prices = VehiclePriceTier::query()
            ->where('vehicle_id', $vehicle->id)
            ->where('tier_key', $tier->value)
            ->where('is_active', true)
            ->with('season')
            ->get()
            ->keyBy(fn (VehiclePriceTier $price): string => $price->season->seasonKey()->value);

        $total = BigRational::zero();
        $currency = null;
        $breakdown = [];

        foreach ($daysBySeason as $season => $days) {
            $price = $prices->get($season);

            if (! $price instanceof VehiclePriceTier) {
                throw new PricingException('price_missing', 'Vehicle price is missing for the selected season and tier.', [
                    'vehicle_id' => $vehicle->id,
                    'season' => $season,
                    'tier' => $tier->value,
                ]);
            }

            if ($currency !== null && $currency !== $price->currency) {
                throw new PricingException('currency_mismatch', 'Price tiers use different currencies.', [
                    'vehicle_id' => $vehicle->id,
                ]);
            }

            $currency = $price->currency;
            $dailyRate = BigRational::of($price->package_total)->dividedBy($price->anchor_days);
            $subtotal = $dailyRate->multipliedBy($days);
            $total = $total->plus($subtotal);

            $breakdown[] = new PriceBreakdownItem(
                season: $season,
                days: $days,
                tier: $tier,
                packageTotal: (int) $price->package_total,
                anchorDays: (int) $price->anchor_days,
                dailyRate: (string) $dailyRate->toScale(6, RoundingMode::HalfUp),
                subtotal: (string) $subtotal->toScale(6, RoundingMode::HalfUp),
            );
        }

        $calculatedTotal = (string) $total->toScale(6, RoundingMode::HalfUp);
        $roundedTotal = (int) (string) $total
            ->dividedBy(100)
            ->toScale(0, RoundingMode::HalfUp)
            ->multipliedBy(100);

        return new PriceQuote(
            vehicleId: $vehicle->id,
            startsOn: $period->startsOn->format('Y-m-d'),
            endsOn: $period->endsOn->format('Y-m-d'),
            totalDays: $period->totalDays(),
            tier: $tier,
            calculatedTotal: $calculatedTotal,
            roundedTotal: $roundedTotal,
            finalTotal: $roundedTotal,
            currency: $currency ?? config('business.currency'),
            breakdown: $breakdown,
            calendarRevision: $calendar['revision'],
        );
    }

    /** @param CalendarState $calendar */
    private function calculatorQuote(Vehicle $vehicle, RentalPeriod $period, array $calendar): PriceQuote
    {
        $rows = $vehicle->priceTiers()->where('is_active', true)->with('season')->get();
        $prices = [];
        $currency = null;
        foreach ($rows as $row) {
            if ($currency !== null && $currency !== $row->currency) {
                throw new PricingException('currency_mismatch', 'Price tiers use different currencies.');
            }
            $currency = $row->currency;
            $prices[$row->season->seasonKey()->value][$row->getRawOriginal('tier_key')] = (int) $row->package_total;
        }
        foreach (PricingCalculator::SEASONS as $season) {
            foreach (PricingCalculator::TIERS as $tier) {
                if (! isset($prices[$season][$tier])) {
                    throw new PricingException('price_missing', 'Calculator requires a complete active price matrix.', ['season' => $season, 'tier' => $tier]);
                }
            }
        }
        $settings = app(PricingCalendarAuthority::class)->effectiveSettings($vehicle->calculation_settings, $calendar);
        $calculation = app(PricingCalculator::class)->quote($prices, $settings, $period);
        $total = $calculation['total'];
        $tier = PricingTier::forDuration($period->totalDays());
        $breakdown = isset($calculation['blocks']) ? array_map(function (array $block) use ($prices, $calculation): PriceBreakdownItem {
            $prorationDays = $block['monthly_proration_days'] ?? null;
            $monthly = $block['months'] === 1 || $prorationDays !== null;
            $blockTier = $monthly ? PricingTier::Month : PricingTier::forDuration($block['days']);

            return new PriceBreakdownItem(
                season: $block['season'], days: $block['days'], tier: $blockTier,
                packageTotal: $monthly ? $block['monthly_rate'] : $prices[$block['season']][$blockTier->value],
                anchorDays: $prorationDays ?? $blockTier->anchorDays(),
                dailyRate: number_format($block['subtotal'] / $block['days'], 6, '.', ''),
                subtotal: number_format($block['subtotal'], 6, '.', ''),
                calculation: ['algorithm' => $calculation['algorithm'], ...$block,
                    'base_total' => $calculation['base_total'], 'total_override' => $calculation['total_override']],
            );
        }, array_values($calculation['blocks'])) : [new PriceBreakdownItem(
            // During an in-place TEST installation, the compatible service may
            // briefly run alongside the previous calculator-v1 implementation.
            season: $calculation['season'], days: $period->totalDays(), tier: $tier,
            packageTotal: $prices[$calculation['season']][$tier->value], anchorDays: $tier->anchorDays(),
            dailyRate: number_format($total / $period->totalDays(), 6, '.', ''), subtotal: number_format($total, 6, '.', ''),
        )];
        if (($calculation['total_override'] ?? null) !== null) {
            // A whole-period override is one agreed total. Retain its automatic basis
            // without inventing an allocation across the calendar months.
            $breakdown = [new PriceBreakdownItem(
                season: $calculation['season'], days: $period->totalDays(), tier: $tier,
                packageTotal: $prices[$calculation['season']][$tier->value], anchorDays: $tier->anchorDays(),
                dailyRate: number_format($total / $period->totalDays(), 6, '.', ''),
                subtotal: number_format($total, 6, '.', ''),
                calculation: [
                    'algorithm' => $calculation['algorithm'],
                    'start_date' => $period->startsOn->format('Y-m-d'), 'end_date' => $period->endsOn->format('Y-m-d'),
                    'months' => $calculation['completed_months'], 'days' => $period->totalDays(),
                    'remainder_days' => $calculation['remainder_days'],
                    'season' => $calculation['season'], 'season_days' => $calculation['season_days'],
                    'tied_seasons' => $calculation['tied_seasons'], 'monthly_rate' => $calculation['monthly_rate'],
                    'subtotal' => $total, 'manual_total' => true,
                    'base_total' => $calculation['base_total'], 'total_override' => $total,
                    'automatic_blocks' => $calculation['blocks'],
                ],
            )];
        }

        return new PriceQuote(
            vehicleId: (int) $vehicle->id,
            startsOn: $period->startsOn->format('Y-m-d'),
            endsOn: $period->endsOn->format('Y-m-d'),
            totalDays: $period->totalDays(),
            tier: $tier,
            calculatedTotal: number_format($total, 6, '.', ''),
            roundedTotal: $total,
            finalTotal: $total,
            currency: $currency,
            breakdown: $breakdown,
            calculation: $calculation,
            calendarRevision: $calendar['revision'],
        );
    }
}
