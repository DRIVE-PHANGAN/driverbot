<?php

namespace App\Domain\Bookings\Data;

final readonly class SwapBookingVehicleData
{
    /** The customer moves to $vehicleId on $swapOn at $swapTime; the rental end stays the same. */
    public function __construct(
        public int $vehicleId,
        public string $swapOn,
        public string $swapTime,
    ) {}
}
