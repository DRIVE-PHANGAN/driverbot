<?php

namespace App\Domain\Bookings\Services;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use App\Domain\Availability\Services\BookingAvailabilityService;
use App\Domain\Bookings\Presenters\BookingContactPresenter;
use App\Domain\Customers\Enums\ContactType;
use App\Domain\Integrations\GoogleCalendar\Services\GoogleCalendarBookingSyncService;
use App\Domain\Shared\Services\AdminAuditService;
use App\Models\Booking;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BookingDetailsService
{
    public function __construct(private readonly BookingAvailabilityService $availability, private readonly AdminAuditService $audit) {}

    /** @param array<string, mixed> $data */
    public function update(Booking $booking, array $data, User $admin, ?string $requestId = null): Booking
    {
        return DB::transaction(function () use ($booking, $data, $admin, $requestId): Booking {
            app(AdminCapabilityAuthorizer::class)->assert($admin->id);
            $this->availability->lockVehicle((int) $booking->vehicle_id);
            $locked = Booking::query()->lockForUpdate()->findOrFail($booking->id);
            if ((int) $locked->details_version !== (int) $data['expected_details_version']) {
                throw ValidationException::withMessages(['expected_details_version' => 'Booking details changed. Reload before saving; your draft has not been applied.']);
            }
            $values = [];
            foreach (['contact_name', 'contact_phone', 'contact_telegram'] as $field) {
                if (array_key_exists($field, $data)) {
                    $values[$field] = trim((string) ($data[$field] ?? ''));
                    if ($field === 'contact_telegram') {
                        $values[$field] = ltrim($values[$field], '@');
                    }
                }
            }
            if (array_key_exists('passport_held_as_deposit', $data)) {
                $values['passport_held_as_deposit'] = (bool) $data['passport_held_as_deposit'];
            }
            if (array_key_exists('incident_amount_thb', $data)) {
                $values['incident_amount_thb'] = $data['incident_amount_thb'] === null ? null
                    : (string) BigDecimal::of((string) $data['incident_amount_thb'])->toScale(2);
            }
            // Delivery fees stay editable at any status, also after completion:
            // Finance counts them as booking income.
            foreach (['delivery_start_fee_thb', 'delivery_finish_fee_thb'] as $field) {
                if (array_key_exists($field, $data)) {
                    $fee = $data[$field] === null ? null : (int) $data[$field];
                    $values[$field] = $fee === 0 ? null : $fee;
                }
            }
            // Omitted reasons are preserved for existing amount-only callers.
            if (array_key_exists('incident_reason', $data)) {
                $reason = trim((string) ($data['incident_reason'] ?? ''));
                $values['incident_reason'] = $reason === '' ? null : $reason;
            }
            // Saving payments or another contact must not turn unchanged verified contacts into corrections.
            $presenter = app(BookingContactPresenter::class);
            foreach (['contact_name' => $presenter->name($locked),
                'contact_phone' => $presenter->value($locked, ContactType::Phone) ?? '',
                'contact_telegram' => ltrim($presenter->value($locked, ContactType::TelegramUsername) ?? '', '@')] as $field => $current) {
                if (array_key_exists($field, $values) && $values[$field] === $current) {
                    $values[$field] = $locked->getAttribute($field);
                }
            }
            foreach (['prepayment', 'deposit'] as $payment) {
                if (! array_key_exists('payments', $data)) {
                    break;
                }
                $input = $data['payments'][$payment];
                $amount = $input['amount'] === null ? null : (string) BigDecimal::of((string) $input['amount'])->toScale(2);
                $currency = (string) $input['currency'];
                $changedAmount = $locked->getAttribute($payment.'_amount') !== $amount
                    || $locked->getAttribute($payment.'_currency') !== $currency;
                $previouslyReceived = $locked->getAttribute($payment.'_received_at') !== null;
                // A receipt for an old amount/currency never silently carries over.
                $received = (bool) $input['received'] && $amount !== null && ! ($changedAmount && $previouslyReceived);
                $values[$payment.'_amount'] = $amount;
                $values[$payment.'_currency'] = $currency;
                $values[$payment.'_received_at'] = $received ? ($locked->getAttribute($payment.'_received_at') ?? now()) : null;
                $values[$payment.'_received_by_admin_id'] = $received ? ($locked->getAttribute($payment.'_received_by_admin_id') ?? $admin->id) : null;
            }
            $old = $locked->only(array_keys($values));
            $locked->forceFill($values);
            if (! $locked->isDirty()) {
                return $locked;
            }
            $locked->forceFill(['details_version' => (int) $locked->details_version + 1])->save();
            $this->audit->record($admin, $locked, 'booking.details_updated', $old, $locked->only(array_keys($values)), $requestId);
            if (array_key_exists('contact_name', $data) && $old['contact_name'] !== $locked->contact_name) {
                app(GoogleCalendarBookingSyncService::class)->recordBookingContactNameChange($locked, $requestId);
            }

            return $locked;
        }, 3);
    }
}
