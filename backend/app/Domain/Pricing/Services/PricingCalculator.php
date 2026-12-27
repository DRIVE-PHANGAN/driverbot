<?php

namespace App\Domain\Pricing\Services;

use App\Domain\Pricing\ValueObjects\RentalPeriod;
use DateTimeImmutable;

/** Server implementation of the customer's price-calculator.html algorithm. */
class PricingCalculator
{
    public const SEASONS = ['high', 'middle', 'low'];

    public const TIERS = ['1d', '7d', '14d', '21d', 'month'];

    public const DAYS = [1, 7, 14, 21, 30];

    /** Interpolation modes for days between two package anchors. */
    public const MODES = ['linear', 'delayed', 'daily_rate', 'package_rate', 'late_discount', 'early_discount'];

    private const PREVIEW_MONTH_DAYS = 31;

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'algorithm' => 'calculator-v1',
            'rules' => ['step' => 50, 'mode' => 'linear', 'holdDays' => 2, 'cap' => true, 'monthly' => true, 'monthlyStart' => 28, 'avg' => true],
            'prefs' => [
                'linkMiddle' => false, 'linkLow' => false,
                'roundSteps' => array_fill_keys(self::SEASONS, array_fill(0, 5, 50)),
                'discounts' => ['middle' => array_fill(0, 5, 10), 'low' => array_fill(0, 5, 21)],
                'seasonCalendar' => ['high', 'high', 'high', 'middle', 'middle', 'low', 'low', 'low', 'low', 'middle', 'middle', 'high'],
            ],
            'dayOverrides' => [],
        ];
    }

    /** @param array<string, int> $prices
     * @param  array<string, mixed>  $settings
     */
    public function daily(int $days, array $prices, array $settings, string $season): int
    {
        $override = $settings['dayOverrides']["{$season}:{$days}"] ?? null;
        if ($override !== null) {
            return (int) $override;
        }

        $p = array_map(fn (string $tier): int => $prices[$tier], self::TIERS);
        $cfg = $settings['rules'];
        if ($days >= 30) {
            return $p[4];
        }
        $exact = array_search($days, self::DAYS, true);
        if ($exact !== false) {
            return $p[$exact];
        }

        $index = 1;
        while ($days > self::DAYS[$index]) {
            $index++;
        }
        [$left, $right, $p1, $p2] = [self::DAYS[$index - 1], self::DAYS[$index], $p[$index - 1], $p[$index]];
        $span = max(1, $right - $left);
        $elapsed = $days - $left;
        $share = $elapsed / $span;
        $daily = $p1 / $left;
        $price = match ($cfg['mode']) {
            'delayed' => (function () use ($cfg, $span, $elapsed, $daily, $p1, $p2): float {
                $hold = min($cfg['holdDays'], $span - 1);

                return $elapsed <= $hold
                    ? $p1 + $daily * $elapsed
                    : $p1 + $daily * $hold + ($p2 - $p1 - $daily * $hold) * (($elapsed - $hold) / max(1, $span - $hold));
            })(),
            // The price per day moves evenly from one package's daily rate to the next.
            'daily_rate' => $days * ($daily + ($p2 / $right - $daily) * $share),
            // Extra days cost the previous package's daily rate until the next package is cheaper.
            'package_rate' => $p1 + $daily * $elapsed,
            // Most of the step to the next package is charged in the first extra days.
            'late_discount' => $p1 + ($p2 - $p1) * sqrt($share),
            // The first extra days are cheap; the total approaches the next package later.
            'early_discount' => $p1 + ($p2 - $p1) * $share * $share,
            default => $p1 + ($p2 - $p1) * $share,
        };
        $step = $cfg['step'];
        // All values are nonnegative; PHP HalfUp is JavaScript Math.round here.
        $price = round($price / $step, 0, PHP_ROUND_HALF_UP) * $step;
        if (! in_array($cfg['mode'], ['linear', 'delayed'], true)) {
            // Newer modes always stay between the two packages they connect,
            // so totals never drop as the rental gets longer. The original
            // modes keep their exact historical behaviour.
            $price = max($p1, min($price, max($p1, $p2)));
        } elseif ($cfg['cap']) {
            $price = min($price, $p2);
        }
        if ($cfg['monthly'] && $days >= $cfg['monthlyStart']) {
            $price = $p[4];
        } elseif ($cfg['avg'] && $price / $days > $p1 / $left) {
            $price = min($price, floor(($p1 / $left * $days) / $step) * $step);
        }

        return max(0, (int) $price);
    }

    /** @param array<string, array<string, int>> $prices
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public function quote(array $prices, array $settings, ?RentalPeriod $period = null, int $days = 1, string $season = 'high'): array
    {
        if ($period !== null) {
            return $this->calendarQuote($prices, $settings, $period);
        }

        // Date-free previews keep the explicit season and 31-day month slots.
        $monthDays = self::PREVIEW_MONTH_DAYS;
        $months = 0;
        $remainder = $days;
        if ($days > $monthDays) {
            $months = intdiv($days - 1, $monthDays);
            $remainder = $days - $months * $monthDays;
        }
        $monthRate = $settings['dayOverrides']["{$season}:{$monthDays}"] ?? $prices[$season]['month'];
        $remainderOverride = $settings['dayOverrides']["{$season}:{$remainder}"] ?? null;
        $prorated = $months > 0 && $remainder < $monthDays && $remainderOverride === null;
        $extra = match (true) {
            $prorated => $this->proratedRemainder($months * $monthRate, $monthRate, $remainder, $monthDays, $monthDays, $settings),
            $remainder > 0 => $this->daily($remainder, $prices[$season], $settings, $season),
            default => 0,
        };
        $total = $settings['dayOverrides']["{$season}:{$days}"] ?? ($months * $monthRate + $extra);

        return [
            'algorithm' => $months > 0 ? 'calculator-v3' : 'calculator-v1', 'mode' => 'days-preview',
            'days' => $days, 'season' => $season, 'season_days' => array_fill_keys(self::SEASONS, 0), 'tied_seasons' => [],
            'completed_months' => $months, 'remainder_days' => $remainder,
            'monthly_rate' => $monthRate, 'remainder_total' => $extra, 'total' => (int) $total,
            'manual_total' => array_key_exists("{$season}:{$days}", $settings['dayOverrides']),
            ...($prorated ? ['monthly_proration_days' => $monthDays] : []),
        ];
    }

    /** @param array<string, array<string, int>> $prices
     * @param  array<string, mixed>  $settings
     * @return array<string, list<int>>
     */
    public function matrix(array $prices, array $settings): array
    {
        $matrix = [];
        foreach (self::SEASONS as $season) {
            $matrix[$season] = array_map(fn (int $day): int => $this->daily($day, $prices[$season], $settings, $season), range(1, 31));
        }

        return $matrix;
    }

    /**
     * New calendar quotes are versioned independently from the unchanged v1 table settings.
     *
     * @param  array<string, array<string, int>>  $prices
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function calendarQuote(array $prices, array $settings, RentalPeriod $period): array
    {
        $blocks = [];
        $months = 0;
        $cursor = $period->startsOn;
        while (($next = $this->anniversary($period->startsOn, $months + 1)) <= $period->endsOn) {
            $blocks[] = $this->calendarBlock($prices, $settings, new RentalPeriod($cursor, $next), 1);
            $cursor = $next;
            $months++;
        }
        $remainder = (int) $cursor->diff($period->endsOn)->format('%a');
        if ($remainder > 0 || $blocks === []) {
            // Cap the automatic daily rate against both neighboring calendar months.
            $prorationDays = $months > 0
                ? max($blocks[$months - 1]['days'], (int) $cursor->diff($next)->format('%a'))
                : null;
            // Keep RentalPeriod's existing same-day-as-one-day semantics.
            $blocks[] = $this->calendarBlock(
                $prices, $settings, new RentalPeriod($cursor, $period->endsOn), 0, $prorationDays,
                array_sum(array_column($blocks, 'subtotal')), $months > 0 ? $blocks[$months - 1]['days'] : 31,
            );
            $remainder = max(1, $remainder);
        }
        $chosen = array_values(array_unique(array_column($blocks, 'season')));
        $season = count($chosen) === 1 ? $chosen[0] : null;
        $days = $period->totalDays();
        $override = $season === null ? null : ($settings['dayOverrides']["{$season}:{$days}"] ?? null);
        $baseTotal = array_sum(array_column($blocks, 'subtotal'));
        $counts = array_fill_keys(self::SEASONS, 0);
        foreach ($blocks as $block) {
            foreach ($block['season_days'] as $key => $count) {
                $counts[$key] += $count;
            }
        }

        return [
            'algorithm' => 'calculator-v3', 'mode' => 'calendar',
            'days' => $days, 'season' => $season, 'chosen_seasons' => $chosen,
            'season_days' => $counts, 'tied_seasons' => count($blocks) === 1 ? $blocks[0]['tied_seasons'] : [],
            'completed_months' => $months, 'remainder_days' => $remainder,
            'monthly_rate' => $season === null ? null : $this->monthlyRate($prices, $settings, $season),
            'remainder_total' => $remainder > 0 ? $blocks[array_key_last($blocks)]['subtotal'] : 0,
            'base_total' => $baseTotal, 'total_override' => $override,
            'total' => (int) ($override ?? $baseTotal), 'manual_total' => $override !== null,
            'blocks' => $blocks,
        ];
    }

    /**
     * @param  array<string, array<string, int>>  $prices
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function calendarBlock(array $prices, array $settings, RentalPeriod $period, int $months, ?int $prorationDays = null, int $precedingTotal = 0, int $averageDays = 31): array
    {
        $counts = array_fill_keys(self::SEASONS, 0);
        foreach ($period->dates() as $date) {
            $counts[$settings['prefs']['seasonCalendar'][(int) $date->format('n') - 1]]++;
        }
        $tied = array_values(array_filter(self::SEASONS, fn (string $key): bool => $counts[$key] === max($counts)));
        // Explicit monthly anchor overrides participate in the cheaper-month tie rule.
        usort($tied, fn (string $a, string $b): int => $this->monthlyRate($prices, $settings, $a) <=> $this->monthlyRate($prices, $settings, $b));
        $season = $tied[0];
        $days = $period->totalDays();
        $rate = $this->monthlyRate($prices, $settings, $season);
        $manualTotal = array_key_exists("{$season}:".($months === 1 ? 30 : $days), $settings['dayOverrides']);
        $prorationDays = $manualTotal ? null : $prorationDays;
        $subtotal = match (true) {
            $months === 1 => $rate,
            $prorationDays !== null => $this->proratedRemainder($precedingTotal, $rate, $days, $prorationDays, $averageDays, $settings),
            default => $this->daily($days, $prices[$season], $settings, $season),
        };

        return [
            'start_date' => $period->startsOn->format('Y-m-d'), 'end_date' => $period->endsOn->format('Y-m-d'),
            'months' => $months, 'days' => $days, 'season' => $season,
            'season_days' => $counts, 'tied_seasons' => $tied, 'monthly_rate' => $rate,
            'subtotal' => $subtotal, 'manual_total' => $manualTotal,
            ...($prorationDays !== null ? ['monthly_proration_days' => $prorationDays] : []),
        ];
    }

    /** @param array<string, mixed> $settings */
    private function proratedRemainder(int $precedingTotal, int $rate, int $days, int $divisor, int $averageDays, array $settings): int
    {
        $step = $settings['rules']['step'];
        $total = $precedingTotal + $rate * $days / $divisor;
        $rounded = (int) (round($total / $step, 0, PHP_ROUND_HALF_UP) * $step);
        $ceiling = $precedingTotal + $rate;
        if ($settings['rules']['avg']) {
            $ceiling = min($ceiling, $precedingTotal + intdiv($rate * $days, $averageDays));
        }
        // Keep the complete months exact and allocate rounding only to the remainder.
        $rounded = max($precedingTotal, min($rounded, intdiv($ceiling, $step) * $step));

        return $rounded - $precedingTotal;
    }

    /**
     * @param  array<string, array<string, int>>  $prices
     * @param  array<string, mixed>  $settings
     */
    private function monthlyRate(array $prices, array $settings, string $season): int
    {
        return (int) ($settings['dayOverrides']["{$season}:30"] ?? $prices[$season]['month']);
    }

    private function anniversary(DateTimeImmutable $start, int $months): DateTimeImmutable
    {
        $first = $start->modify('first day of this month')->modify("+{$months} months");

        return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), min((int) $start->format('j'), (int) $first->format('t')));
    }
}
