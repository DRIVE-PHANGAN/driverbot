<?php

namespace App\Domain\Bookings\Data;

use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Enums\BookingStatus;
use DateTimeInterface;

final readonly class CreateBookingData
{
    public function __construct(
        public int $customerId,
        public int $vehicleId,
        public string $startsOn,
        public string $endsOn,
        public BookingSource $source,
        public BookingStatus $initialStatus = BookingStatus::Pending,
        public ?string $pickupTime = null,
        public ?string $returnTime = null,
        public ?string $clientComment = null,
        public ?string $adminNote = null,
        public ?string $depositNote = null,
        public int $helmetsQuantity = 0,
        public bool $deliveryRequired = false,
        public ?string $deliveryAddress = null,
        public ?DateTimeInterface $termsAcceptedAt = null,
        public ?string $termsVersion = null,
        public bool $rentalPolicyOverride = false,
        public ?string $rentalPolicyOverrideReason = null,
        public string $entryMode = 'standard',
        public ?string $historicalReason = null,
        public bool $historicalConfirmed = false,
        public ?int $manualTotal = null,
        public ?string $manualPriceReason = null,
    ) {}
}
