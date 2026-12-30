<?php

namespace App\Domain\Availability\Presenters;

use App\Domain\Availability\Enums\OccupancyType;
use App\Domain\Availability\ValueObjects\CompletedBookingRange;
use App\Domain\Vehicles\Services\VehicleIconService;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Vehicle;
use App\Models\VehicleOccupancy;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Collection;

class AdminTimelinePresenter
{
    /**
     * @param  Collection<int, Vehicle>  $vehicles
     * @param  Collection<int, VehicleOccupancy>  $occupancies
     * @param  Collection<int, VehicleOccupancy>  $blockingOccupancies
     * @param  Collection<int, Booking>|null  $completedBookings
     * @return array{range: array{starts_on: string, ends_on: string, days: int, today: string}, dates: list<array<string, mixed>>, rows: list<array<string, mixed>>, stats: array<string, int>}
     */
    public function present(
        Collection $vehicles,
        Collection $occupancies,
        Collection $blockingOccupancies,
        string $startsOn,
        string $endsOn,
        ?Collection $completedBookings = null,
    ): array {
        $timezone = (string) config('business.timezone', 'Asia/Bangkok');
        $rangeStart = CarbonImmutable::parse($startsOn, $timezone)->startOfDay();
        $rangeEnd = CarbonImmutable::parse($endsOn, $timezone)->startOfDay();
        $today = CarbonImmutable::now($timezone)->toDateString();
        $dates = $this->dates($rangeStart, $rangeEnd, $today);
        $byVehicle = $occupancies->groupBy('vehicle_id');
        $blockingByVehicle = $blockingOccupancies->groupBy('vehicle_id');
        $historyByVehicle = ($completedBookings ?? collect())->groupBy('vehicle_id');
        $occupiedVehicles = 0;

        $rows = array_values($vehicles->map(function (Vehicle $vehicle) use ($byVehicle, $blockingByVehicle, $historyByVehicle, $rangeStart, $rangeEnd, &$occupiedVehicles): array {
            $vehicleOccupancies = $byVehicle->get($vehicle->id, collect());
            $vehicleBlockingOccupancies = $blockingByVehicle->get($vehicle->id, collect());

            if ($vehicleBlockingOccupancies->isNotEmpty()) {
                $occupiedVehicles++;
            }

            $category = $vehicle->category;
            $selection = $this->selectionDays($vehicleBlockingOccupancies, $rangeStart, $rangeEnd);

            return [
                'id' => (int) $vehicle->id,
                'name' => (string) $vehicle->name,
                'type' => (string) $vehicle->getRawOriginal('type'),
                'inventory_code' => $this->nullableString($vehicle->inventory_code),
                'is_active' => (bool) $vehicle->is_active,
                'is_visible' => (bool) $vehicle->is_visible_for_booking,
                'icon_url' => app(VehicleIconService::class)->url($vehicle),
                'category' => $category instanceof Category ? [
                    'id' => (int) $category->id,
                    'name' => (string) $category->name,
                ] : null,
                'occupancies' => $vehicleOccupancies
                    ->map(fn (VehicleOccupancy $occupancy): array => $this->occupancy($occupancy, $rangeStart, $rangeEnd))
                    ->concat($historyByVehicle->get($vehicle->id, collect())->map(fn (Booking $booking): array => $this->history($booking, $rangeStart, $rangeEnd)))
                    ->values()
                    ->all(),
                'blocked_ranges' => $selection['blocked_ranges'],
                'partial_day_indices' => $selection['partial_day_indices'],
            ];
        })->all());

        return [
            'range' => [
                'starts_on' => $rangeStart->toDateString(),
                'ends_on' => $rangeEnd->toDateString(),
                'days' => count($dates),
                'today' => $today,
            ],
            'dates' => $dates,
            'rows' => $rows,
            'stats' => [
                'vehicles' => $vehicles->count(),
                'occupied' => $occupiedVehicles,
                'available' => max(0, $vehicles->count() - $occupiedVehicles),
                'occupancies' => $blockingOccupancies->count(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function history(Booking $booking, CarbonImmutable $rangeStart, CarbonImmutable $rangeEnd): array
    {
        $range = CompletedBookingRange::fromBooking($booking);
        $start = $range->startsOn;
        $end = $range->endsOn;
        $visibleStart = $start->max($rangeStart);
        $visibleEnd = $end->min($rangeEnd);

        return [
            'id' => 'completed:'.$booking->public_id,
            'type' => 'booking',
            'status' => 'completed',
            'is_history' => true,
            'label' => $booking->contact_name ?? ($booking->customer instanceof Customer ? (string) $booking->customer->name : 'Booking'),
            'blocks_availability' => false,
            'starts_on' => $start->toDateString(),
            'ends_on' => $end->toDateString(),
            'starts_at' => $range->startsAt?->toIso8601String(),
            'ends_at' => $range->endsAt?->toIso8601String(),
            'interval_precision' => $range->startsAt !== null && $range->endsAt !== null ? 'exact' : 'conservative',
            'scheduled_starts_on' => $booking->starts_on->format('Y-m-d'),
            'scheduled_ends_on' => $booking->ends_on->format('Y-m-d'),
            'completed_at' => $booking->completed_at?->setTimezone('Asia/Bangkok')->toIso8601String(),
            'completion_time_verified' => $range->completionTimeVerified,
            'return_time_recorded' => $range->completionTimeVerified || ($booking->historical_entry && $range->startsAt !== null && $range->endsAt !== null),
            'start_index' => (int) $rangeStart->diffInDays($visibleStart),
            'span_days' => ((int) $visibleStart->diffInDays($visibleEnd)) + 1,
            'continues_before' => $start->lt($rangeStart),
            'continues_after' => $end->gt($rangeEnd),
            'booking_public_id' => (string) $booking->public_id,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function dates(CarbonImmutable $start, CarbonImmutable $end, string $today): array
    {
        $dates = [];
        $start->locale(request()->cookie('admin_locale') === 'ru' ? 'ru' : 'en');

        for ($date = $start; $date->lessThanOrEqualTo($end); $date = $date->addDay()) {
            $dates[] = [
                'date' => $date->toDateString(),
                'day' => (int) $date->format('j'),
                'weekday' => $date->translatedFormat('D'),
                'month' => $date->translatedFormat('F'),
                'is_weekend' => $date->isWeekend(),
                'is_today' => $date->toDateString() === $today,
            ];
        }

        return $dates;
    }

    /** @return array<string, mixed> */
    private function occupancy(VehicleOccupancy $occupancy, CarbonImmutable $rangeStart, CarbonImmutable $rangeEnd): array
    {
        $start = $this->date($occupancy, 'starts_on');
        $end = $this->date($occupancy, 'ends_on');
        $visibleStart = $start->lessThan($rangeStart) ? $rangeStart : $start;
        $visibleEnd = $end->greaterThan($rangeEnd) ? $rangeEnd : $end;
        $booking = $occupancy->booking;
        $customer = $booking?->customer;
        $type = $occupancy->occupancyType();

        return [
            'id' => (int) $occupancy->id,
            'type' => $type->value,
            'status' => $type === OccupancyType::Maintenance
                ? 'maintenance'
                : $booking?->bookingStatus()->value,
            'label' => $type === OccupancyType::Maintenance
                ? ($this->nullableString($occupancy->label) ?? 'Maintenance')
                : ($booking->contact_name ?? ($customer instanceof Customer ? (string) $customer->name : 'Booking')),
            'blocks_availability' => (bool) $occupancy->blocks_availability,
            'starts_on' => $start->toDateString(),
            'ends_on' => $end->toDateString(),
            'starts_at' => $occupancy->starts_at?->setTimezone('Asia/Bangkok')->toIso8601String(),
            'ends_at' => $occupancy->ends_at?->setTimezone('Asia/Bangkok')->toIso8601String(),
            'interval_precision' => $occupancy->interval_precision,
            'start_index' => (int) $rangeStart->diffInDays($visibleStart),
            'span_days' => ((int) $visibleStart->diffInDays($visibleEnd)) + 1,
            'continues_before' => $start->lessThan($rangeStart),
            'continues_after' => $end->greaterThan($rangeEnd),
            'booking_public_id' => $booking instanceof Booking ? (string) $booking->public_id : null,
        ];
    }

    /**
     * Selection is provisional: partial days remain selectable until exact-time quote.
     *
     * @param  Collection<int, VehicleOccupancy>  $occupancies
     * @return array{blocked_ranges: list<array{start_index: int, span_days: int}>, partial_day_indices: list<int>}
     */
    private function selectionDays(Collection $occupancies, CarbonImmutable $rangeStart, CarbonImmutable $rangeEnd): array
    {
        $rows = $occupancies->sortBy(fn (VehicleOccupancy $row) => $row->starts_at->getTimestamp());
        $blocked = [];
        $partial = [];
        for ($date = $rangeStart, $index = 0; $date->lte($rangeEnd); $date = $date->addDay(), $index++) {
            $end = $date->addDay();
            $cursor = $date;
            $touched = false;
            foreach ($rows as $row) {
                if ($row->starts_at->gte($end) || $row->ends_at->lte($date)) {
                    continue;
                }
                $touched = true;
                if ($row->starts_at->lte($cursor) && $row->ends_at->gt($cursor)) {
                    $cursor = CarbonImmutable::instance($row->ends_at);
                }
            }
            if ($cursor->gte($end)) {
                $last = count($blocked) - 1;
                if ($last >= 0 && $blocked[$last]['start_index'] + $blocked[$last]['span_days'] === $index) {
                    $blocked[$last] = ['start_index' => $blocked[$last]['start_index'], 'span_days' => $blocked[$last]['span_days'] + 1];
                } else {
                    $blocked[] = ['start_index' => $index, 'span_days' => 1];
                }
            } elseif ($touched) {
                $partial[] = $index;
            }
        }

        return ['blocked_ranges' => $blocked, 'partial_day_indices' => $partial];
    }

    private function date(VehicleOccupancy $occupancy, string $attribute): CarbonImmutable
    {
        $value = $occupancy->getAttribute($attribute);
        $date = $value instanceof DateTimeInterface
            ? $value->format('Y-m-d')
            : substr((string) $occupancy->getRawOriginal($attribute), 0, 10);

        return CarbonImmutable::parse($date, (string) config('business.timezone', 'Asia/Bangkok'))->startOfDay();
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
