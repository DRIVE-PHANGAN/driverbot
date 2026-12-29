<?php

return [
    'contacts' => [
        'heading' => 'Request contacts', 'request_source' => 'Request source', 'preferred' => 'Preferred channel', 'not_set' => 'Not specified',
        'phone' => 'Phone', 'email' => 'Email', 'telegram_username' => 'Telegram', 'whatsapp' => 'WhatsApp',
        'verified' => 'Verified', 'unverified' => 'Not verified', 'booking' => 'Booking correction', 'booking_snapshot' => 'Submitted with request', 'customer_profile' => 'Customer profile',
    ],
    'price_per_day' => ':total (:per_day per day)',
    'delivery' => ['requested' => 'requested (price to be agreed)', 'none' => 'no'],
    'booking_sources' => ['website' => 'Website', 'telegram' => 'Telegram bot', 'admin_phone' => 'Admin: phone', 'admin_whatsapp' => 'Admin: WhatsApp', 'admin_instagram' => 'Admin: Instagram', 'admin_manual' => 'Admin: manual entry'],
    'customer' => [
        'pending' => "<b>Request :booking received</b>\nCustomer: :customer\nVehicle: :vehicle\nRental period: :period\nRental days: :days\nTotal: :price\nWe will process your request within 48 hours and before the rental starts. Until confirmation, the vehicle remains available to other customers.",
        'approved' => "<b>Booking :booking confirmed</b>\nVehicle: :vehicle\nRental period: :period\nRental days: :days\nTotal: :price",
        'cancelled' => "<b>Booking :booking cancelled</b>\nVehicle: :vehicle\nRental period: :period\nRental days: :days\nPlease contact the manager if you need more details.",
        'cancelled_with_reason' => "<b>Booking :booking cancelled</b>\nVehicle: :vehicle\nRental period: :period\nRental days: :days\nReason: :reason\nPlease contact the manager if you need more details.",
        'expired' => "<b>Request :booking expired</b>\nThe request was not confirmed before its deadline. Please choose different dates or a vehicle, or contact the manager.",
        'cancelled_unavailable' => "<b>Request :booking closed</b>\nSorry, the scooter is no longer available for your dates. Please choose different dates or a vehicle.",
        'dates_changed' => "<b>Booking :booking dates changed</b>\nPrevious: :old_period\nNew: :new_period\nRental days: :days\nCurrent total: :price",
        'price_changed' => "<b>Booking :booking total changed</b>\nVehicle: :vehicle\nRental period: :period\nRental days: :days\nNew total: :price",
        'reminder_pickup_day' => "<b>Your rental :booking starts today</b>\nVehicle: :vehicle\nRental period: :period\nRental days: :days\nTotal: :price",
        'reminder_pickup_one_hour' => "<b>Your rental :booking starts in one hour</b>\nVehicle: :vehicle\nPickup: :period",
    ],
    'admin' => [
        'google_calendar_sync_failed' => "<b>Google Calendar synchronization failed</b>\nBooking: #:booking\nEvent: :event_type\nOperation: :operation\nRevision: :revision\nAttempts: :attempts",
        'pending_reminder' => "<b>Request :booking needs a decision</b>\nCustomer: :customer\nVehicle: :vehicle\nRental period: :period\nRental days: :days\nTotal: :price",
        'pending' => "<b>New request :booking</b>\nCustomer: :customer\nPhone: :phone\nTelegram: :telegram\nVehicle: :vehicle\nRental period: :period\nRental days: :days\nTotal: :price\nHelmets: :helmets\nDelivery: :delivery\nAddress: :address\nComment: :comment",
        'dates_changed_by_client' => "<b>Customer changed the dates of booking :booking</b>\nCustomer: :customer\nPhone: :phone\nTelegram: :telegram\nVehicle: :vehicle\nWas: :old_period\nNow: :new_period\nRental days: :days\nNew total: :price",
        'options_changed_by_client' => "<b>Customer changed the options of booking :booking</b>\nCustomer: :customer\nPhone: :phone\nTelegram: :telegram\nVehicle: :vehicle\nPeriod: :period\nHelmets: :helmets\nDelivery: :delivery\nAddress: :address",
        'cancelled_by_client' => "<b>Customer cancelled booking :booking</b>\nCustomer: :customer\nPhone: :phone\nTelegram: :telegram\nVehicle: :vehicle\nRental period: :period",
        'confirmed_by_client' => "<b>Customer confirmed booking :booking by link</b>\nCustomer: :customer\nPhone: :phone\nTelegram: :telegram\nVehicle: :vehicle\nRental period: :period\nRental days: :days\nTotal: :price",
        'expired' => "<b>Booking request :booking expired</b>\nCustomer: :customer\nPhone: :phone\nTelegram: :telegram\nVehicle: :vehicle\nRental period: :period\nRental days: :days\nThe request was not confirmed before the deadline and the vehicle was released.",
    ],
    'buttons' => [
        'open_admin' => 'Open admin',
        'booking_details' => 'Booking details',
        'create_booking' => 'Create a new request',
        'other_dates' => '📅 Other dates',
        'other_vehicle' => '🛵 Another bike',
    ],
];
