<?php

namespace App\Domain\Website;

use App\Domain\Bookings\Services\CustomerRentalPolicy;
use Carbon\CarbonImmutable;

/** Website requests retain the existing fixed 12:00 Bangkok pickup model. */
class WebsitePickupDate
{
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now('Asia/Bangkok')->startOfDay();
    }

    public static function earliest(): CarbonImmutable
    {
        return CustomerRentalPolicy::earliest();
    }
}
