<?php

namespace App\Domain\Availability\ValueObjects;

use App\Domain\Pricing\ValueObjects\RentalPeriod;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Physical occupancy only; tariff day counting remains RentalPeriod's contract. */
final readonly class RentalInterval
{
    public const TIMEZONE = 'Asia/Bangkok';

    public function __construct(
        public CarbonImmutable $startsAt,
        public CarbonImmutable $endsAt,
        public string $precision,
    ) {
        if (! $endsAt->isAfter($startsAt)) {
            throw new InvalidArgumentException('Rental occupancy must be a positive interval.');
        }
    }

    public static function fromDates(string $startsOn, string $endsOn, ?string $pickupTime = null, ?string $returnTime = null, bool $maintenance = false): self
    {
        RentalPeriod::fromStrings($startsOn, $endsOn, self::TIMEZONE);
        $known = ! $maintenance && self::validTime($pickupTime) && self::validTime($returnTime);
        if ($known) {
            return new self(
                CarbonImmutable::parse($startsOn.' '.$pickupTime, self::TIMEZONE),
                CarbonImmutable::parse($endsOn.' '.$returnTime, self::TIMEZONE),
                'exact',
            );
        }

        return new self(
            CarbonImmutable::parse($startsOn, self::TIMEZONE)->startOfDay(),
            CarbonImmutable::parse($endsOn, self::TIMEZONE)->addDay()->startOfDay(),
            $maintenance ? 'maintenance' : 'conservative',
        );
    }

    public static function publicPeriod(string $startsOn, string $endsOn): self
    {
        return self::fromDates($startsOn, $endsOn, '12:00', '12:00');
    }

    public function overlaps(self $other): bool
    {
        return $this->startsAt->lt($other->endsAt) && $this->endsAt->gt($other->startsAt);
    }

    /** @return array{starts_at:string,ends_at:string,interval_precision:string} */
    public function attributes(): array
    {
        return [
            'starts_at' => $this->startsAt->utc()->format('Y-m-d H:i:sP'),
            'ends_at' => $this->endsAt->utc()->format('Y-m-d H:i:sP'),
            'interval_precision' => $this->precision,
        ];
    }

    private static function validTime(?string $time): bool
    {
        return is_string($time) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $time) === 1;
    }
}
