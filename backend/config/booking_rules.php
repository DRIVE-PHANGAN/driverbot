<?php

// Booking rules that the owner may tune. Kept apart from config/business.php,
// which the production release treats as a critical, unchanging contract.
return [
    // A confirmed booking can be cancelled, or its dates changed, by the customer
    // only this many days before pickup; later it goes through the manager.
    'customer_cancellation_days' => (int) env('BOOKING_CUSTOMER_CANCELLATION_DAYS', 17),
];
