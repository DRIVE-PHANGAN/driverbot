<?php

namespace App\Domain\Operations\Queries;

use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Presenters\AdminBookingPresenter;
use App\Domain\Bookings\Presenters\BookingContactPresenter;
use App\Domain\Bookings\Support\BookingNextEvent;
use App\Models\Booking;
use App\Models\Vehicle;
use App\Models\VehicleOccupancy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** Day-to-day work for the dashboard: pickups and returns ahead, things that need attention, free fleet. */
class DashboardOperations
{
    /** Days of pickups / returns sent to the page; the page switches between 1, 2, 3 and 7 days itself. */
    public const AGENDA_DAYS = 7;

    private const AGENDA_LIMIT = 200;

    private const ATTENTION_LIMIT = 8;

    /** A request waiting longer than this is marked as slow. */
    public const SLOW_REQUEST_MINUTES = 120;

    public function __construct(private readonly AdminBookingPresenter $presenter) {}

    /** @return list<array<string, mixed>> */
    public function agenda(CarbonImmutable $now): array
    {
        $first = $now->toDateString();
        $last = $now->addDays(self::AGENDA_DAYS - 1)->toDateString();

        return array_values($this->baseQuery()
            ->whereIn('status', BookingNextEvent::OPEN_STATUSES)
            ->whereRaw(BookingNextEvent::SQL_DATE.' >= ?', [$first])
            ->whereRaw(BookingNextEvent::SQL_DATE.' <= ?', [$last])
            ->orderByRaw(BookingNextEvent::SQL_DATE)
            ->orderByRaw(BookingNextEvent::SQL_TIME.' IS NULL')
            ->orderByRaw(BookingNextEvent::SQL_TIME)
            ->orderBy('id')
            ->limit(self::AGENDA_LIMIT)
            ->get()
            ->map(fn (Booking $booking): array => $this->presenter->listItem($booking))
            ->all());
    }

    /**
     * @return array<string, array{count: int, items: list<array<string, mixed>>}>
     */
    public function attention(CarbonImmutable $now): array
    {
        $today = $now->toDateString();
        $tomorrow = $now->addDay()->toDateString();

        $overdueReturns = $this->lateOnly($this->baseQuery()
            ->where('status', BookingStatus::Active->value)
            ->whereDate('ends_on', '<=', $today)
            ->orderBy('ends_on')
            ->orderBy('return_time')
            ->get(), $now);

        $overduePickups = $this->lateOnly($this->baseQuery()
            ->where('status', BookingStatus::Approved->value)
            ->whereDate('starts_on', '<=', $today)
            ->orderBy('starts_on')
            ->orderBy('pickup_time')
            ->get(), $now);

        $requests = $this->baseQuery()
            ->where('status', BookingStatus::Pending->value)
            ->orderBy('created_at')
            ->get();

        $noDocuments = $this->baseQuery()
            ->where('status', BookingStatus::Approved->value)
            ->whereDate('starts_on', '>=', $today)
            ->whereDate('starts_on', '<=', $tomorrow)
            ->doesntHave('documents')
            ->orderBy('starts_on')
            ->orderBy('pickup_time')
            ->get();

        $noPrice = $this->baseQuery()
            ->whereIn('status', [BookingStatus::Approved->value, BookingStatus::Active->value])
            ->doesntHave('latestPriceSnapshot')
            ->orderBy('starts_on')
            ->get();

        return [
            'overdue_returns' => $this->group($overdueReturns, $now),
            'overdue_pickups' => $this->group($overduePickups, $now),
            'requests' => $this->group($requests, $now),
            'no_documents' => $this->group($noDocuments, $now),
            'no_price' => $this->group($noPrice, $now),
        ];
    }

    /** @return list<array{type: string, total: int, free: int}> */
    public function fleetByType(CarbonImmutable $now): array
    {
        $today = $now->toDateString();
        $totals = Vehicle::query()
            ->where('is_active', true)
            ->toBase()
            ->selectRaw('type, COUNT(*) as total')
            ->groupBy('type')
            ->pluck('total', 'type');
        $busy = VehicleOccupancy::query()
            ->join('vehicles', 'vehicles.id', '=', 'vehicle_occupancies.vehicle_id')
            ->where('vehicles.is_active', true)
            ->where('vehicle_occupancies.blocks_availability', true)
            ->whereDate('vehicle_occupancies.starts_on', '<=', $today)
            ->whereDate('vehicle_occupancies.ends_on', '>=', $today)
            ->toBase()
            ->selectRaw('vehicles.type as type, COUNT(DISTINCT vehicle_occupancies.vehicle_id) as busy')
            ->groupBy('vehicles.type')
            ->pluck('busy', 'type');

        return array_values($totals
            ->map(fn (mixed $total, string $type): array => [
                'type' => $type,
                'total' => (int) $total,
                'free' => max(0, (int) $total - (int) ($busy[$type] ?? 0)),
            ])
            ->sortBy('type')
            ->all());
    }

    /**
     * Bookings whose pickup or return is already late (an earlier day, or today past the time).
     *
     * @param  Collection<int, Booking>  $bookings
     * @return Collection<int, Booking>
     */
    private function lateOnly(Collection $bookings, CarbonImmutable $now): Collection
    {
        return $bookings
            ->filter(function (Booking $booking) use ($now): bool {
                $event = BookingNextEvent::for($booking, $now);

                return $event !== null && ($event['overdue'] || $event['late']);
            })
            ->values();
    }

    /** @return Builder<Booking> */
    private function baseQuery(): Builder
    {
        return Booking::query()
            ->with(['customer.contacts', 'vehicle', 'latestPriceSnapshot'])
            ->withCount('documents');
    }

    /**
     * @param  Collection<int, Booking>  $bookings
     * @return array{count: int, items: list<array<string, mixed>>}
     */
    private function group(Collection $bookings, CarbonImmutable $now): array
    {
        return [
            'count' => $bookings->count(),
            'items' => array_values($bookings
                ->take(self::ATTENTION_LIMIT)
                ->map(function (Booking $booking) use ($now): array {
                    $created = $booking->created_at === null
                        ? null
                        : CarbonImmutable::parse($booking->created_at)->setTimezone($now->getTimezone());

                    return [
                        'public_id' => (string) $booking->public_id,
                        'status' => $booking->bookingStatus()->value,
                        'customer' => app(BookingContactPresenter::class)->name($booking),
                        'vehicle' => (string) $booking->vehicle->name,
                        'vehicle_type' => (string) $booking->vehicle->getRawOriginal('type'),
                        'starts_on' => $booking->starts_on->format('Y-m-d'),
                        'ends_on' => $booking->ends_on->format('Y-m-d'),
                        'next_event' => BookingNextEvent::for($booking, $now),
                        'waiting_minutes' => $created === null ? null : max(0, (int) $created->diffInMinutes($now)),
                    ];
                })
                ->all()),
        ];
    }
}
