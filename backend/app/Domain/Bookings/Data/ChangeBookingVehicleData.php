<?php

namespace App\Domain\Bookings\Data;

final readonly class ChangeBookingVehicleData
{
    /** @param bool $acceptNewPrice true: a new automatic price for the new vehicle; false: the current agreed price stays. */
    public function __construct(
        public int $vehicleId,
        public bool $acceptNewPrice,
    ) {}
}
