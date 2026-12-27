<?php

namespace App\Domain\Bookings\Queries;

use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Services\BookingSwapChain;
use App\Domain\Bookings\Support\BookingNextEvent;
use App\Models\Booking;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\LazyCollection;

class AdminBookingQuery
{
    /** Preset tabs of the bookings list. The first six follow the next pickup or return. */
    public const SCOPES = ['upcoming', 'today', 'tomorrow', 'week', 'overdue', 'requests', 'active', 'all', 'archive'];

    /** Scopes that are about the next pickup / return and are sorted by it by default. */
    public const EVENT_SCOPES = ['upcoming', 'today', 'tomorrow', 'week', 'overdue', 'requests'];

    public const DEFAULT_SCOPE = 'upcoming';

    public const SORTS = ['event', 'created_at', 'updated_at', 'starts_on', 'ends_on', 'status', 'vehicle'];

    private const ARCHIVE_STATUSES = [
        BookingStatus::Completed->value,
        BookingStatus::Cancelled->value,
        BookingStatus::CancelledByClient->value,
        BookingStatus::CancelledUnavailable->value,
        BookingStatus::Expired->value,
        BookingStatus::NoShow->value,
    ];

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Booking>
     */
    public function paginate(array $filters): LengthAwarePaginator
    {
        $perPage = in_array((int) ($filters['per_page'] ?? 25), [15, 25, 50], true)
            ? (int) $filters['per_page']
            : 25;

        return $this->sorted($this->filtered($filters), $filters)
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LazyCollection<int, Booking>
     */
    public function getForExport(array $filters): LazyCollection
    {
        return $this->sorted($this->filtered($filters), $filters)->lazy(500);
    }

    /**
     * Number of pickups and returns per day for the given days, with the same filters as the list.
     * Used for the day headers, so a day split across pages still shows its full count.
     *
     * @param  array<string, mixed>  $filters
     * @param  list<string>  $dates
     * @return array<string, array{pickups: int, returns: int}>
     */
    public function eventDayCounts(array $filters, array $dates): array
    {
        $dates = array_values(array_unique(array_filter($dates)));

        if ($dates === []) {
            return [];
        }

        $query = Booking::query();
        $this->applyFilters($query, $filters);

        $rows = $query
            ->whereIn('status', BookingNextEvent::OPEN_STATUSES)
            ->whereRaw(BookingNextEvent::SQL_DATE.' in ('.implode(',', array_fill(0, count($dates), '?')).')', $dates)
            ->selectRaw(BookingNextEvent::SQL_DATE." as event_on, SUM(CASE WHEN bookings.status = 'active' THEN 1 ELSE 0 END) as returns, COUNT(*) as total")
            ->groupByRaw(BookingNextEvent::SQL_DATE)
            ->toBase()
            ->get();

        $counts = [];
        foreach ($rows as $row) {
            $returns = (int) $row->returns;
            $counts[substr((string) $row->event_on, 0, 10)] = ['pickups' => (int) $row->total - $returns, 'returns' => $returns];
        }

        return $counts;
    }

    /**
     * Counts for the preset tabs (without the other filters).
     *
     * @return array<string, int>
     */
    public function scopeCounts(): array
    {
        $counts = [];
        foreach (self::EVENT_SCOPES as $scope) {
            $query = Booking::query();
            $this->applyScope($query, $scope);
            app(BookingSwapChain::class)->onePerChain($query, fn (Builder $previous) => $this->applyScope($previous, $scope));
            $counts[$scope] = $query->count();
        }

        return $counts;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Booking>
     */
    private function filtered(array $filters): Builder
    {
        $query = Booking::query()
            ->with(['customer.contacts', 'vehicle', 'latestPriceSnapshot'])
            ->withCount('documents');

        $this->applyFilters($query, $filters);

        return $query;
    }

    /**
     * @param  Builder<Booking>  $query
     * @param  array<string, mixed>  $filters
     * @return Builder<Booking>
     */
    private function sorted(Builder $query, array $filters): Builder
    {
        [$sort, $direction] = $this->sorting($filters);

        if ($sort === 'event') {
            // Pickups and returns on one time line; bookings without a time go last within their day.
            return $query
                ->orderByRaw(BookingNextEvent::SQL_DATE.' '.$direction)
                ->orderByRaw(BookingNextEvent::SQL_TIME.' IS NULL')
                ->orderByRaw(BookingNextEvent::SQL_TIME.' '.$direction)
                ->orderBy('id');
        }

        return $query
            ->when(
                $sort === 'vehicle',
                fn (Builder $query) => $query->orderBy(
                    Vehicle::query()->select('name')->whereColumn('vehicles.id', 'bookings.vehicle_id'),
                    $direction,
                ),
                fn (Builder $query) => $query->orderBy($sort, $direction),
            )
            ->orderByDesc('id');
    }

    /**
     * @param  Builder<Booking>  $query
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters(Builder $query, array $filters, bool $onePerChain = true): void
    {
        if ($onePerChain) {
            // A rental with a bike swap is one row, not one row per bike.
            app(BookingSwapChain::class)->onePerChain($query, fn (Builder $previous) => $this->applyFilters($previous, $filters, false));
        }
        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            $query->where(function (Builder $query) use ($search): void {
                $query
                    ->whereLike('public_id', "%{$search}%")
                    ->orWhereHas('customer', function (Builder $query) use ($search): void {
                        $query->whereLike('name', "%{$search}%")
                            ->orWhereHas('contacts', fn (Builder $query) => $query
                                ->whereLike('value', "%{$search}%")
                                ->orWhereLike('normalized_value', "%{$search}%"));
                    })
                    ->orWhereHas('vehicle', fn (Builder $query) => $query
                        ->whereLike('name', "%{$search}%")
                        ->orWhereLike('inventory_code', "%{$search}%"));
            });
        }

        $status = BookingStatus::tryFrom((string) ($filters['status'] ?? ''));

        if ($status instanceof BookingStatus) {
            $query->where('status', $status->value);
        } else {
            $this->applyScope($query, (string) ($filters['scope'] ?? self::DEFAULT_SCOPE));
        }

        $event = (string) ($filters['event'] ?? '');

        if ($event === 'pickup') {
            $query->whereIn('status', BookingNextEvent::PICKUP_STATUSES);
        } elseif ($event === 'return') {
            $query->where('status', BookingStatus::Active->value);
        }

        if (($filters['delivery'] ?? null) === 'yes') {
            $query->where('delivery_required', true);
        } elseif (($filters['delivery'] ?? null) === 'no') {
            $query->where('delivery_required', false);
        }

        if (is_numeric($filters['vehicle_id'] ?? null)) {
            $query->where('vehicle_id', (int) $filters['vehicle_id']);
        }

        if (is_string($filters['vehicle_type'] ?? null) && $filters['vehicle_type'] !== '') {
            $query->whereHas('vehicle', fn (Builder $query) => $query->where('type', $filters['vehicle_type']));
        }

        if (is_string($filters['source'] ?? null) && $filters['source'] !== '') {
            $query->where('source', $filters['source']);
        }

        if (is_string($filters['starts_from'] ?? null) && $filters['starts_from'] !== '') {
            $query->where('ends_on', '>=', $filters['starts_from']);
        }

        if (is_string($filters['starts_to'] ?? null) && $filters['starts_to'] !== '') {
            $query->where('starts_on', '<=', $filters['starts_to']);
        }

        if (($filters['documents'] ?? null) === 'yes') {
            $query->has('documents');
        } elseif (($filters['documents'] ?? null) === 'no') {
            $query->doesntHave('documents');
        }
    }

    /** @param  Builder<Booking>  $query */
    private function applyScope(Builder $query, string $scope): void
    {
        $today = CarbonImmutable::now((string) config('business.timezone', 'Asia/Bangkok'))->startOfDay();
        $eventDate = BookingNextEvent::SQL_DATE;

        match ($scope) {
            'upcoming', 'active' => $query->where(fn (Builder $active) => $active
                ->whereIn('status', BookingNextEvent::OPEN_STATUSES)
                // A request closed because the bike was confirmed for someone else stays in sight
                // next to the others until its dates pass, so the team knows it was there.
                ->orWhere(fn (Builder $closed) => $closed
                    ->where('status', BookingStatus::CancelledUnavailable->value)
                    ->whereDate('ends_on', '>=', $today->toDateString()))),
            'today' => $query->whereIn('status', BookingNextEvent::OPEN_STATUSES)
                ->whereRaw("{$eventDate} = ?", [$today->toDateString()]),
            'tomorrow' => $query->whereIn('status', BookingNextEvent::OPEN_STATUSES)
                ->whereRaw("{$eventDate} = ?", [$today->addDay()->toDateString()]),
            'week' => $query->whereIn('status', BookingNextEvent::OPEN_STATUSES)
                ->whereRaw("{$eventDate} >= ?", [$today->toDateString()])
                ->whereRaw("{$eventDate} <= ?", [$today->addDays(6)->toDateString()]),
            'overdue' => $query->whereIn('status', [BookingStatus::Approved->value, BookingStatus::Active->value])
                ->whereRaw("{$eventDate} < ?", [$today->toDateString()]),
            'requests' => $query->where('status', BookingStatus::Pending->value),
            'archive' => $query->whereIn('status', self::ARCHIVE_STATUSES),
            default => null,
        };
    }

    /** @param array<string, mixed> $filters
     * @return array{string, 'asc'|'desc'}
     */
    private function sorting(array $filters): array
    {
        $eventOrder = in_array((string) ($filters['scope'] ?? self::DEFAULT_SCOPE), self::EVENT_SCOPES, true);
        $sort = in_array($filters['sort'] ?? null, self::SORTS, true)
            ? (string) $filters['sort']
            : ($eventOrder ? 'event' : 'created_at');
        $direction = match ($filters['direction'] ?? null) {
            'asc' => 'asc',
            'desc' => 'desc',
            default => $eventOrder ? 'asc' : 'desc',
        };

        return [$sort, $direction];
    }
}
