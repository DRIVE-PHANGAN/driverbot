<?php

namespace App\Http\Controllers;

use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Operations\Queries\DashboardCharts;
use App\Domain\Operations\Queries\DashboardOperations;
use App\Models\Booking;
use App\Models\Vehicle;
use App\Models\VehicleOccupancy;
use Carbon\CarbonImmutable;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(DashboardCharts $charts, DashboardOperations $operations): Response
    {
        $timezone = (string) config('business.timezone');
        $now = CarbonImmutable::now($timezone);
        $today = $now->toDateString();
        $activeVehicles = Vehicle::query()->where('is_active', true)->count();
        $occupiedToday = VehicleOccupancy::query()
            ->whereHas('vehicle', fn ($query) => $query->where('is_active', true))
            ->where('blocks_availability', true)
            ->where('starts_on', '<=', $today)
            ->where('ends_on', '>=', $today)
            ->distinct('vehicle_id')
            ->count('vehicle_id');
        $attention = $operations->attention($now);

        return Inertia::render('Dashboard', [
            'today' => $today,
            'now' => $now->format('H:i'),
            'summary' => [
                'pending' => Booking::query()->where('status', BookingStatus::Pending->value)->count(),
                'pickups_today' => Booking::query()
                    ->where('status', BookingStatus::Approved->value)
                    ->whereDate('starts_on', $today)
                    ->count(),
                'returns_today' => Booking::query()
                    ->where('status', BookingStatus::Active->value)
                    ->whereDate('ends_on', $today)
                    ->count(),
                'overdue' => $attention['overdue_returns']['count'] + $attention['overdue_pickups']['count'],
                'active' => Booking::query()->where('status', BookingStatus::Active->value)->count(),
                'completed' => Booking::query()->where('status', BookingStatus::Completed->value)->count(),
                'available_vehicles' => max(0, $activeVehicles - $occupiedToday),
                'active_vehicles' => $activeVehicles,
            ],
            'agenda' => $operations->agenda($now),
            'attention' => $attention,
            'fleetByType' => $operations->fleetByType($now),
            'slowRequestMinutes' => DashboardOperations::SLOW_REQUEST_MINUTES,
            'charts' => $charts->build(CarbonImmutable::parse($today, $timezone)),
        ]);
    }
}
