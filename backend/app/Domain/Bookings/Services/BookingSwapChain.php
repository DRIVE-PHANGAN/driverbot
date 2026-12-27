<?php

namespace App\Domain\Bookings\Services;

use App\Models\Booking;
use App\Models\BookingGroup;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * A rental with a bike swap is stored as a chain of ordinary bookings (each with its own bike
 * and dates, so availability and pricing stay per bike). Everywhere people look at it, the chain
 * is shown as one booking: whole dates, the bikes in order and one total.
 */
class BookingSwapChain
{
    /**
     * Every piece of the chain this booking belongs to, in date order; empty if it has no swap.
     *
     * @return Collection<int, Booking>
     */
    public function pieces(Booking $booking): Collection
    {
        if ($booking->swapped_from_booking_id === null && ! Booking::query()->where('swapped_from_booking_id', $booking->id)->exists()) {
            return new Collection;
        }
        $root = $booking;
        for ($guard = 0; $root->swapped_from_booking_id !== null && $guard < 50; $guard++) {
            $parent = Booking::query()->find($root->swapped_from_booking_id);
            if (! $parent instanceof Booking) {
                break;
            }
            $root = $parent;
        }
        $pieces = new Collection([$root]);
        $frontier = [$root->id];
        for ($guard = 0; $frontier !== [] && $guard < 50; $guard++) {
            $children = Booking::query()->whereIn('swapped_from_booking_id', $frontier)->get();
            $pieces = $pieces->concat($children);
            $frontier = $children->pluck('id')->all();
        }
        $pieces = $pieces->unique('id');
        $pieces->load(['vehicle', 'latestPriceSnapshot']);

        return $pieces->sortBy(fn (Booking $piece): string => self::date($piece, 'starts_on').' '.$piece->getRawOriginal('pickup_time'))->values();
    }

    /**
     * The chain as one booking, or null when this booking has no swap.
     *
     * @return array{starts_on: string, ends_on: string, pickup_time: string|null, return_time: string|null, total_days: int,
     *     total: array{final_total: int, currency: string}|null, vehicle_names: list<string>, vehicles: list<Vehicle>, pieces: int}|null
     */
    public function summary(Booking $booking): ?array
    {
        $live = $this->live($this->pieces($booking));
        if ($live->count() < 2) {
            return null;
        }
        $first = $live->first();
        $last = $live->last();
        $currencies = $live->map(fn (Booking $piece): ?string => $piece->latestPriceSnapshot?->currency)->unique();
        $priced = $live->every(fn (Booking $piece): bool => $piece->latestPriceSnapshot !== null) && $currencies->count() === 1;
        $vehicles = [];
        foreach ($live as $piece) {
            if ($piece->vehicle instanceof Vehicle && (end($vehicles) ?: null)?->id !== $piece->vehicle->id) {
                $vehicles[] = $piece->vehicle;
            }
        }
        $start = self::date($first, 'starts_on');
        $end = self::date($last, 'ends_on');

        return [
            'starts_on' => $start,
            'ends_on' => $end,
            'pickup_time' => self::time($first, 'pickup_time'),
            'return_time' => self::time($last, 'return_time'),
            'total_days' => max(1, (int) CarbonImmutable::parse($start)->diffInDays(CarbonImmutable::parse($end))),
            'total' => ! $priced ? null : [
                'final_total' => (int) $live->sum(fn (Booking $piece): int => (int) $piece->latestPriceSnapshot?->final_total),
                'currency' => (string) $currencies->first(),
            ],
            'vehicle_names' => array_map(fn (Vehicle $vehicle): string => (string) $vehicle->name, $vehicles),
            'vehicles' => $vehicles,
            'pieces' => $live->count(),
        ];
    }

    /**
     * Keeps one row per chain in a list: hides a piece when the piece it continues also matches.
     *
     * @param  Builder<Booking>  $query
     * @param  callable(Builder<Booking>): mixed  $sameFilters  applies the list's filters to the previous piece
     */
    public function onePerChain(Builder $query, callable $sameFilters): void
    {
        $previous = Booking::query()->select('id');
        $sameFilters($previous);
        $query->where(fn (Builder $query) => $query
            ->whereNull('swapped_from_booking_id')
            ->orWhereNotIn('swapped_from_booking_id', $previous));
    }

    /**
     * @param  Collection<int, Booking>  $pieces
     * @return Collection<int, Booking>
     */
    public function live(Collection $pieces): Collection
    {
        $removed = array_map(fn ($status): string => $status->value, BookingGroup::REMOVED_STATUSES);

        return $pieces->filter(fn (Booking $piece): bool => ! in_array($piece->getRawOriginal('status'), $removed, true))->values();
    }

    private static function date(Booking $booking, string $attribute): string
    {
        $value = $booking->getAttribute($attribute);

        return $value instanceof DateTimeInterface ? $value->format('Y-m-d') : substr((string) $booking->getRawOriginal($attribute), 0, 10);
    }

    private static function time(Booking $booking, string $attribute): ?string
    {
        $value = $booking->getRawOriginal($attribute);

        return is_string($value) && $value !== '' ? substr($value, 0, 5) : null;
    }
}
