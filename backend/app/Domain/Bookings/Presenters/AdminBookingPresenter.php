<?php

namespace App\Domain\Bookings\Presenters;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use App\Domain\Availability\Presenters\AdminVehicleCalendar;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Services\BookingExtensionService;
use App\Domain\Bookings\Services\BookingOfferLinkService;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Bookings\Services\BookingSwapChain;
use App\Domain\Bookings\Support\BookingNextEvent;
use App\Domain\Customers\Enums\ContactType;
use App\Domain\Vehicles\Services\VehicleIconService;
use App\Domain\Vehicles\Services\VehiclePhotoService;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\BookingExtension;
use App\Models\BookingGroup;
use App\Models\BookingPriceSnapshot;
use App\Models\BookingStatusHistory;
use App\Models\Customer;
use App\Models\ServiceApiClient;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Arr;

class AdminBookingPresenter
{
    /** @return array<string, mixed> */
    public function reviewerListItem(Booking $booking): array
    {
        // An explicit projection prevents new financial fields from leaking into operator responses.
        return Arr::only($this->listItem($booking), [
            'public_id', 'status', 'source', 'historical_entry', 'historical_recorded_at',
            'customer', 'vehicle', 'starts_on', 'ends_on', 'pickup_time', 'return_time',
            'total_days', 'client_comment', 'admin_note', 'created_at', 'updated_at', 'swap', 'next_event',
        ]);
    }

    /** @return array<string, mixed> */
    public function reviewerDetail(Booking $booking): array
    {
        $returnDate = $this->date($booking, 'ends_on');
        $returnTime = $this->time($booking, 'return_time');
        $scheduledReturn = CarbonImmutable::parse($returnDate.' '.($returnTime ?? '00:00:00'), $this->timezone());

        return [
            ...$this->reviewerListItem($booking),
            'pending_expires_at' => $this->dateTime($booking->pending_expires_at),
            'options' => $booking->only(['helmets_quantity', 'delivery_required', 'delivery_address']),
            'completion_is_early' => now($this->timezone())->isBefore($scheduledReturn),
            'planned_return' => ['date' => $returnDate, 'at' => $returnTime === null ? null : $scheduledReturn->toIso8601String(),
                'timezone' => $this->timezone()],
            'status_history' => $booking->statusHistory->map(fn (BookingStatusHistory $history): array => [
                'from_status' => $history->getRawOriginal('from_status'),
                'to_status' => $history->getRawOriginal('to_status'),
                'created_at' => $this->dateTime($history->created_at),
            ])->values()->all(),
            'actions' => array_fill_keys(['approve', 'offer_link', 'reject', 'activate', 'cancel', 'no_show', 'change_dates', 'change_vehicle', 'reoffer', 'edit_note',
                'recalculate_price', 'override_price', 'extend', 'restore_completion', 'add_vehicle', 'approve_group', 'swap_vehicle'], false)
                + ['complete' => $booking->bookingStatus() === BookingStatus::Active
                    && app(AdminCapabilityAuthorizer::class)->allows($this->authenticatedAdminId(), 'complete_rentals')],
        ];
    }

    /** @return array<string, mixed> */
    public function listItem(Booking $booking): array
    {
        $snapshot = $booking->latestPriceSnapshot;
        $chain = app(BookingSwapChain::class)->summary($booking);

        return $this->mergeSwapChain([
            'public_id' => (string) $booking->public_id,
            'status' => $booking->bookingStatus()->value,
            'source' => (string) $booking->getRawOriginal('source'),
            'historical_entry' => (bool) $booking->historical_entry,
            'historical_recorded_at' => $this->dateTime($booking->historical_recorded_at),
            'customer' => [
                'id' => (int) $booking->customer->id,
                'name' => app(BookingContactPresenter::class)->name($booking),
                'phone' => app(BookingContactPresenter::class)->value($booking, ContactType::Phone),
                'telegram' => app(BookingContactPresenter::class)->value($booking, ContactType::TelegramUsername),
                'contacts' => app(BookingContactPresenter::class)->contacts($booking),
                'preferred_contact_channel' => app(BookingContactPresenter::class)->preferred($booking),
            ],
            'vehicle' => [
                'id' => (int) $booking->vehicle->id,
                'name' => (string) $booking->vehicle->name,
                'type' => (string) $booking->vehicle->getRawOriginal('type'),
                'inventory_code' => $this->nullableString($booking->vehicle->inventory_code),
                'icon_url' => app(VehicleIconService::class)->url($booking->vehicle),
            ],
            'starts_on' => $this->date($booking, 'starts_on'),
            'ends_on' => $this->date($booking, 'ends_on'),
            'pickup_time' => $this->time($booking, 'pickup_time'),
            'return_time' => $this->time($booking, 'return_time'),
            'total_days' => $this->totalDays($booking),
            'price' => $snapshot instanceof BookingPriceSnapshot ? $this->priceSummary($snapshot) : null,
            'documents_count' => (int) $booking->documents_count,
            'client_comment' => $this->nullableString($booking->client_comment),
            'admin_note' => $this->nullableString($booking->admin_note),
            'deposit_note' => $this->nullableString($booking->deposit_note),
            'details_version' => (int) $booking->details_version,
            'payments' => $booking->paymentsSummary(),
            'next_event' => BookingNextEvent::for($booking),
            'created_at' => $this->dateTime($booking->created_at),
            'updated_at' => $this->dateTime($booking->updated_at),
        ], $chain);
    }

    /**
     * A rental with a bike swap is one row: whole dates, the bikes in order and one total.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>|null  $chain
     * @return array<string, mixed>
     */
    private function mergeSwapChain(array $item, ?array $chain): array
    {
        if ($chain === null) {
            return [...$item, 'swap' => null];
        }
        $item['vehicle']['name'] = implode(' → ', $chain['vehicle_names']);
        $item['starts_on'] = $chain['starts_on'];
        $item['ends_on'] = $chain['ends_on'];
        $item['pickup_time'] = $chain['pickup_time'];
        $item['return_time'] = $chain['return_time'];
        $item['total_days'] = $chain['total_days'];
        if ($chain['total'] !== null && is_array($item['price'] ?? null)) {
            // The swap only re-split the agreed total between the bikes: show it as one price.
            $item['price'] = [...$item['price'], 'final_total' => $chain['total']['final_total'],
                'calculated_total' => (string) $chain['total']['final_total'], 'rounded_total' => null, 'currency' => $chain['total']['currency'],
                'pricing_source' => 'automatic', 'total_days' => $chain['total_days'], 'extension' => null];
        }

        return [...$item, 'swap' => ['bikes' => count($chain['vehicle_names']), 'pieces' => $chain['pieces']]];
    }

    /** @return list<string> */
    public function csvHeaders(): array
    {
        return [
            'booking_id',
            'status',
            'source',
            'client_name',
            'phone',
            'telegram_username',
            'vehicle_name',
            'vehicle_type',
            'start_date',
            'end_date',
            'start_time',
            'days',
            'calculated_total',
            'final_total',
            'currency',
            'payment_note',
            'helmets_quantity',
            'delivery_required',
            'delivery_address',
            'terms_version',
            'terms_accepted_at',
            'documents_status',
            'client_comment',
            'admin_note',
            'created_at',
            'updated_at',
        ];
    }

    /** @return list<int|string|null> */
    public function csvRow(Booking $booking): array
    {
        $snapshot = $booking->latestPriceSnapshot;

        return [
            (string) $booking->public_id,
            $booking->bookingStatus()->value,
            (string) $booking->getRawOriginal('source'),
            app(BookingContactPresenter::class)->name($booking),
            app(BookingContactPresenter::class)->value($booking, ContactType::Phone),
            app(BookingContactPresenter::class)->value($booking, ContactType::TelegramUsername),
            (string) $booking->vehicle->name,
            (string) $booking->vehicle->getRawOriginal('type'),
            $this->date($booking, 'starts_on'),
            $this->date($booking, 'ends_on'),
            $this->time($booking, 'pickup_time'),
            $this->totalDays($booking),
            $snapshot instanceof BookingPriceSnapshot ? (string) $snapshot->calculated_total : null,
            $snapshot instanceof BookingPriceSnapshot ? (int) $snapshot->final_total : null,
            $snapshot instanceof BookingPriceSnapshot ? (string) $snapshot->currency : null,
            $this->nullableString($booking->deposit_note),
            (int) $booking->helmets_quantity,
            (bool) $booking->delivery_required ? 'yes' : 'no',
            $this->nullableString($booking->delivery_address),
            $this->nullableString($booking->terms_version),
            $this->dateTime($booking->terms_accepted_at),
            (int) $booking->documents_count > 0 ? 'yes' : 'no',
            $this->nullableString($booking->client_comment),
            $this->nullableString($booking->admin_note),
            $this->dateTime($booking->created_at),
            $this->dateTime($booking->updated_at),
        ];
    }

    /** @return array<string, mixed> */
    public function detail(Booking $booking): array
    {
        $photo = $booking->vehicle->photos->firstWhere('is_primary', true) ?? $booking->vehicle->photos->first();
        $timezone = $this->timezone();
        $returnDate = $this->date($booking, 'ends_on');
        $returnTime = $this->nullableString($booking->getRawOriginal('return_time'));
        $scheduledReturn = CarbonImmutable::parse($returnDate.' '.($returnTime ?? '00:00:00'), $timezone);

        return [
            ...$this->withListTotal($this->listItem($booking), $booking),
            'passport_held_as_deposit' => (bool) $booking->passport_held_as_deposit,
            'incident_amount_thb' => $booking->incident_amount_thb,
            'incident_reason' => $this->nullableString($booking->incident_reason),
            'vehicle_photo_url' => $photo === null ? null : app(VehiclePhotoService::class)->url($photo),
            'share_whatsapp_url' => $this->shareWhatsappUrl(),
            'share_telegram_url' => $this->shareTelegramUrl(),
            'share_maps_url' => $this->shareMapsUrl(),
            'vehicle_photos' => $booking->vehicle->photos->sortBy(fn ($photo): array => [! $photo->is_primary, (int) $photo->sort_order, (int) $photo->id])->take(3)->map(fn ($photo): array => [
                'id' => (int) $photo->id,
                'url' => app(VehiclePhotoService::class)->url($photo),
                'alt' => $this->nullableString($photo->alt_text) ?? (string) $booking->vehicle->name,
            ])->values()->all(),
            'vehicle_calendar' => app(AdminVehicleCalendar::class)->forBooking($booking),
            'completed_at' => $this->dateTime($booking->completed_at),
            'completion_history_id' => $booking->statusHistory->sortByDesc('id')->first()?->id,
            'completion_is_early' => now($timezone)->isBefore($scheduledReturn),
            'planned_return' => [
                'date' => $returnDate,
                'at' => $returnTime === null ? null : $scheduledReturn->toIso8601String(),
                'timezone' => $timezone,
            ],
            'cancellation_reason' => $this->nullableString($booking->cancellation_reason),
            'no_show_reason' => $this->nullableString($booking->no_show_reason),
            'options' => [
                'helmets_quantity' => (int) $booking->helmets_quantity,
                'delivery_required' => (bool) $booking->delivery_required,
                'delivery_address' => $this->nullableString($booking->delivery_address),
                'delivery_start_fee_thb' => $booking->delivery_start_fee_thb === null ? null : (int) $booking->delivery_start_fee_thb,
                'delivery_finish_fee_thb' => $booking->delivery_finish_fee_thb === null ? null : (int) $booking->delivery_finish_fee_thb,
            ],
            'terms' => $booking->terms_accepted_at === null ? null : [
                'version' => $this->nullableString($booking->terms_version),
                'accepted_at' => $this->dateTime($booking->terms_accepted_at),
            ],
            'pending_expires_at' => $this->dateTime($booking->pending_expires_at),
            'created_by_admin' => $booking->createdByAdmin === null ? null : [
                'id' => (int) $booking->createdByAdmin->id,
                'name' => (string) $booking->createdByAdmin->name,
            ],
            'created_by' => $this->createdBy($booking),
            'change_log' => $this->changeLog($booking),
            'price_snapshots' => $booking->priceSnapshots
                ->map(fn (BookingPriceSnapshot $snapshot): array => [
                    ...$this->priceSummary($snapshot),
                    'version' => (int) $snapshot->version,
                    'total_days' => (int) $snapshot->total_days,
                    'tier_key' => (string) $snapshot->getRawOriginal('tier_key'),
                    'calculated_total' => (string) $snapshot->calculated_total,
                    'rounded_total' => (int) $snapshot->rounded_total,
                    'manual_total' => is_numeric($snapshot->manual_total) ? (int) $snapshot->manual_total : null,
                    'pricing_source' => $snapshot->pricingSource()->value,
                    'override_reason' => $this->nullableString($snapshot->override_reason),
                    'breakdown' => $snapshot->breakdownItems(),
                    'calculated_at' => $this->dateTime($snapshot->calculated_at),
                    'overridden_by_admin' => $snapshot->overriddenByAdmin === null ? null : [
                        'id' => (int) $snapshot->overriddenByAdmin->id,
                        'name' => (string) $snapshot->overriddenByAdmin->name,
                    ],
                ])
                ->values()
                ->all(),
            'status_history' => $booking->statusHistory
                ->sortByDesc('created_at')
                ->map(fn (BookingStatusHistory $history): array => [
                    'id' => (int) $history->id,
                    'from_status' => $this->nullableString($history->getRawOriginal('from_status')),
                    'to_status' => (string) $history->getRawOriginal('to_status'),
                    'actor_type' => (string) $history->getRawOriginal('actor_type'),
                    'actor_name' => $this->actorName($history),
                    'reason' => $this->nullableString($history->reason),
                    'context' => $history->contextValues(),
                    'created_at' => $this->dateTime($history->created_at),
                ])
                ->values()
                ->all(),
            'documents' => $booking->documents->map(fn ($document): array => [
                'id' => (int) $document->id,
                'type' => (string) $document->type,
                'filename' => (string) $document->original_filename,
                'download_url' => route('documents.download', $document),
                'created_at' => $this->dateTime($document->created_at),
            ])->values()->all(),
            'vehicle_changes' => $this->vehicleChanges($booking),
            'reoffers' => $this->reoffers($booking),
            'group' => $this->group($booking),
            'swap_chain' => $this->swapChain($booking),
            'actions' => $this->actions($booking),
            'extension_context' => app(BookingExtensionService::class)->context($booking),
            'extensions' => $booking->extensions->map(fn (BookingExtension $extension): array => $this->extension($extension))->all(),
        ];
    }

    /** @return list<array{id: int, from: string, to: string, price_mode: string, previous_total: int|null, final_total: int|null, actor_name: string|null, created_at: string|null}> */
    private function vehicleChanges(Booking $booking): array
    {
        $logs = AuditLog::query()->where('subject_type', Booking::class)->where('subject_id', (string) $booking->public_id)
            ->where('action', 'booking.vehicle_changed')->orderByDesc('id')->limit(50)->get();
        $admins = User::query()->whereIn('id', $logs->pluck('actor_admin_id')->filter()->unique())->pluck('name', 'id');

        return array_values($logs->map(fn (AuditLog $log): array => [
            'id' => (int) $log->id,
            'from' => (string) ($log->old_values['vehicle_name'] ?? ''),
            'to' => (string) ($log->new_values['vehicle_name'] ?? ''),
            'price_mode' => (string) ($log->new_values['price_mode'] ?? 'keep'),
            'previous_total' => is_numeric($log->old_values['final_total'] ?? null) ? (int) $log->old_values['final_total'] : null,
            'final_total' => is_numeric($log->new_values['final_total'] ?? null) ? (int) $log->new_values['final_total'] : null,
            'actor_name' => $log->actor_admin_id === null ? null : $this->nullableString($admins->get($log->actor_admin_id)),
            'created_at' => $this->dateTime($log->created_at),
        ])->all());
    }

    /**
     * Links between a closed request and the new requests offered instead of it.
     *
     * @return array{offered: list<array{public_id: string, vehicle_name: string, actor_name: string|null, created_at: string|null}>, replaces: array{public_id: string, vehicle_name: string}|null}
     */
    private function reoffers(Booking $booking): array
    {
        $offered = AuditLog::query()->where('subject_type', Booking::class)->where('subject_id', (string) $booking->public_id)
            ->where('action', 'booking.reoffered')->orderByDesc('id')->limit(20)->get();
        $admins = User::query()->whereIn('id', $offered->pluck('actor_admin_id')->filter()->unique())->pluck('name', 'id');
        $source = AuditLog::query()->where('subject_type', Booking::class)->where('action', 'booking.reoffered')
            ->where('new_values->booking_public_id', (string) $booking->public_id)->latest('id')->first();

        return [
            'offered' => array_values($offered->map(fn (AuditLog $log): array => [
                'public_id' => (string) ($log->new_values['booking_public_id'] ?? ''),
                'vehicle_name' => (string) ($log->new_values['vehicle_name'] ?? ''),
                'actor_name' => $log->actor_admin_id === null ? null : $this->nullableString($admins->get($log->actor_admin_id)),
                'created_at' => $this->dateTime($log->created_at),
            ])->all()),
            'replaces' => $source === null ? null : [
                'public_id' => (string) $source->subject_id,
                'vehicle_name' => (string) ($source->old_values['vehicle_name'] ?? ''),
            ],
        ];
    }

    /** @return array<string, bool> */
    private function actions(Booking $booking): array
    {
        $status = $booking->bookingStatus();
        $completion = $booking->statusHistory->sortByDesc('id')->first();

        return [
            'approve' => $status === BookingStatus::Pending && (bool) $booking->pendingExpiresAt()?->isFuture(),
            'offer_link' => $status === BookingStatus::Pending && (bool) $booking->pendingExpiresAt()?->isFuture(),
            'reject' => $status === BookingStatus::Pending && ($booking->pendingExpiresAt() === null || $booking->pendingExpiresAt()->isFuture()),
            'activate' => $status === BookingStatus::Approved,
            'complete' => $status === BookingStatus::Active,
            'restore_completion' => $status === BookingStatus::Completed && $booking->completed_at !== null
                && $completion instanceof BookingStatusHistory
                && $completion->getRawOriginal('from_status') === BookingStatus::Active->value
                && $completion->getRawOriginal('to_status') === BookingStatus::Completed->value
                && $completion->getRawOriginal('actor_type') === 'admin' && $completion->actor_admin_id !== null
                && app(AdminCapabilityAuthorizer::class)->allows($this->authenticatedAdminId(), 'manage'),
            'cancel' => in_array($status, [BookingStatus::Pending, BookingStatus::Approved, BookingStatus::Active], true),
            'no_show' => $status === BookingStatus::Approved && ! now($this->timezone())->isBefore($this->startsAt($booking)),
            'change_dates' => in_array($status, [BookingStatus::Pending, BookingStatus::Approved, BookingStatus::Active], true),
            'change_vehicle' => in_array($status, [BookingStatus::Pending, BookingStatus::Approved, BookingStatus::Active], true),
            'reoffer' => in_array($status, BookingService::REOFFERABLE_STATUSES, true)
                && $booking->starts_on->format('Y-m-d') >= now($this->timezone())->format('Y-m-d'),
            'edit_note' => true,
            'recalculate_price' => in_array($status, [BookingStatus::Pending, BookingStatus::Approved, BookingStatus::Active], true),
            'override_price' => in_array($status, [BookingStatus::Pending, BookingStatus::Approved, BookingStatus::Active], true),
            'extend' => $this->canExtend($booking),
            'add_vehicle' => $status === BookingStatus::Pending && (bool) $booking->pendingExpiresAt()?->isFuture(),
            'swap_vehicle' => in_array($status, [BookingStatus::Approved, BookingStatus::Active], true)
                && $booking->ends_on->diffInDays($booking->starts_on, true) >= 2,
            'approve_group' => $booking->booking_group_id !== null && $status === BookingStatus::Pending && (bool) $booking->pendingExpiresAt()?->isFuture(),
        ];
    }

    /**
     * One rental split by bike swaps: every piece (own bike and dates) in date order,
     * and the total of the pieces that were not cancelled.
     *
     * @return array<string, mixed>|null
     */
    private function swapChain(Booking $booking): ?array
    {
        $pieces = app(BookingSwapChain::class)->pieces($booking);
        if ($pieces->isEmpty()) {
            return null;
        }
        $removed = array_map(fn (BookingStatus $status): string => $status->value, BookingGroup::REMOVED_STATUSES);
        $live = $pieces->filter(fn (Booking $piece): bool => ! in_array($piece->getRawOriginal('status'), $removed, true));
        $currencies = $live->map(fn (Booking $piece): ?string => $piece->latestPriceSnapshot?->currency)->unique();
        $priced = $live->isNotEmpty() && $live->every(fn (Booking $piece): bool => $piece->latestPriceSnapshot !== null) && $currencies->count() === 1;

        return [
            'total' => ! $priced ? null : [
                'final_total' => (int) $live->sum(fn (Booking $piece): int => (int) $piece->latestPriceSnapshot?->final_total),
                'currency' => (string) $currencies->first(),
            ],
            'starts_on' => $live->isEmpty() ? null : $this->date($live->first(), 'starts_on'),
            'ends_on' => $live->isEmpty() ? null : $this->date($live->last(), 'ends_on'),
            'bookings' => $pieces->map(fn (Booking $piece): array => [
                'public_id' => (string) $piece->public_id,
                'vehicle_name' => (string) $piece->vehicle?->name,
                'status' => (string) $piece->getRawOriginal('status'),
                'starts_on' => $this->date($piece, 'starts_on'),
                'ends_on' => $this->date($piece, 'ends_on'),
                'pickup_time' => $this->time($piece, 'pickup_time'),
                'return_time' => $this->time($piece, 'return_time'),
                'final_total' => $piece->latestPriceSnapshot === null ? null : (int) $piece->latestPriceSnapshot->final_total,
                'currency' => $piece->latestPriceSnapshot?->currency,
                'total_days' => $piece->latestPriceSnapshot === null ? null : (int) $piece->latestPriceSnapshot->total_days,
                'current' => (int) $piece->id === (int) $booking->id,
                'removed' => in_array($piece->getRawOriginal('status'), $removed, true),
            ])->all(),
        ];
    }

    /**
     * The other bikes booked together with this one and their combined total.
     *
     * @return array<string, mixed>|null
     */
    private function group(Booking $booking): ?array
    {
        $group = $booking->booking_group_id === null ? null : BookingGroup::query()->find($booking->booking_group_id);
        if (! $group instanceof BookingGroup) {
            return null;
        }
        $bookings = $group->bookings()->with(['vehicle', 'latestPriceSnapshot'])->get();
        $removed = array_map(fn (BookingStatus $status): string => $status->value, BookingGroup::REMOVED_STATUSES);
        $members = $bookings->filter(fn (Booking $member): bool => ! in_array($member->getRawOriginal('status'), $removed, true));
        $currencies = $members->map(fn (Booking $member): ?string => $member->latestPriceSnapshot?->currency)->unique();
        $priced = $members->every(fn (Booking $member): bool => $member->latestPriceSnapshot !== null) && $currencies->count() === 1;

        return [
            'public_id' => (string) $group->public_id,
            'same_period' => BookingOfferLinkService::sharesPeriod($members),
            'total' => ! $priced || $members->isEmpty() ? null : [
                'final_total' => (int) $members->sum(fn (Booking $member): int => (int) $member->latestPriceSnapshot?->final_total),
                'currency' => (string) $currencies->first(),
            ],
            'bookings' => $bookings->map(fn (Booking $member): array => [
                'public_id' => (string) $member->public_id,
                'vehicle_id' => (int) $member->vehicle_id,
                'vehicle_name' => (string) $member->vehicle?->name,
                'status' => (string) $member->getRawOriginal('status'),
                'starts_on' => $this->date($member, 'starts_on'),
                'ends_on' => $this->date($member, 'ends_on'),
                'final_total' => $member->latestPriceSnapshot === null ? null : (int) $member->latestPriceSnapshot->final_total,
                'currency' => $member->latestPriceSnapshot?->currency,
                'current' => (int) $member->id === (int) $booking->id,
                'removed' => in_array($member->getRawOriginal('status'), $removed, true),
            ])->values()->all(),
        ];
    }

    /**
     * The booking page's price also carries list_total: what the same days cost at
     * the vehicle's 1-day price, so the share card can show the price before the
     * long-rental or manual discount. A bike swap shows one agreed total: none there.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function withListTotal(array $item, Booking $booking): array
    {
        if (! is_array($item['price'] ?? null) || ($item['swap'] ?? null) !== null) {
            return $item;
        }

        $item['price']['list_total'] = $this->listTotal($booking);

        return $item;
    }

    private function listTotal(Booking $booking): ?int
    {
        $snapshot = $booking->latestPriceSnapshot;
        $items = $snapshot instanceof BookingPriceSnapshot ? $snapshot->breakdownItems() : [];

        if ($items === []) {
            return null;
        }

        $oneDay = [];

        foreach ($booking->vehicle->priceTiers()->with('season')->where('tier_key', '1d')->get() as $tier) {
            $oneDay[$tier->season->seasonKey()->value] = (int) $tier->package_total;
        }

        $total = 0;

        foreach ($items as $line) {
            $season = is_string($line['season'] ?? null) ? $line['season'] : '';
            $days = is_numeric($line['days'] ?? null) ? (int) $line['days'] : 0;

            if (($oneDay[$season] ?? 0) <= 0 || $days <= 0) {
                return null;
            }

            $total += $days * $oneDay[$season];
        }

        return $total;
    }

    /** @return array{final_total: int, calculated_total: string, currency: string, pricing_source: string} */
    private function priceSummary(BookingPriceSnapshot $snapshot): array
    {
        return [
            'final_total' => (int) $snapshot->final_total,
            'calculated_total' => (string) $snapshot->calculated_total,
            'rounded_total' => (int) $snapshot->rounded_total,
            'currency' => (string) $snapshot->currency,
            'pricing_source' => $snapshot->pricingSource()->value,
            'total_days' => (int) $snapshot->total_days,
            'extension' => ($extension = BookingExtension::query()->where('result_price_snapshot_id', $snapshot->id)->first()) === null ? null : $this->extension($extension),
        ];
    }

    /** @return array{id: int, base_price_snapshot_id: int, result_price_snapshot_id: int, previous_total: int, surcharge: int, new_total: int, added_days: int, total_days: int, currency: string, previous_ends_on: string, previous_return_time: string|null, ends_on: string, return_time: string|null, reason: string, created_at: string|null, actor: array{id: int|null, name: string}} */
    public function extension(BookingExtension $extension): array
    {
        $base = $extension->baseSnapshot;
        $result = $extension->resultSnapshot;

        return ['id' => (int) $extension->id, 'base_price_snapshot_id' => (int) $base->id,
            'result_price_snapshot_id' => (int) $result->id, 'previous_total' => (int) $base->final_total,
            'surcharge' => (int) $extension->surcharge, 'new_total' => (int) $result->final_total,
            'added_days' => max(0, (int) $result->total_days - (int) $base->total_days), 'total_days' => (int) $result->total_days,
            'currency' => $result->currency, 'previous_ends_on' => $extension->previous_ends_on->format('Y-m-d'),
            'previous_return_time' => $extension->previous_return_time === null ? null : substr($extension->previous_return_time, 0, 5),
            'ends_on' => $extension->ends_on->format('Y-m-d'), 'return_time' => $extension->return_time === null ? null : substr($extension->return_time, 0, 5),
            'reason' => $extension->reason, 'created_at' => $this->dateTime($extension->created_at),
            'actor' => ['id' => $extension->actor_admin_id, 'name' => $extension->actor_name]];
    }

    private function authenticatedAdminId(): ?int
    {
        $user = auth()->user();

        return $user instanceof User ? $user->id : null;
    }

    private function canExtend(Booking $booking): bool
    {
        return in_array($booking->bookingStatus(), [BookingStatus::Approved, BookingStatus::Active], true)
            && app(AdminCapabilityAuthorizer::class)->allows($this->authenticatedAdminId(), 'extend_bookings')
            && $booking->priceSnapshots()->exists();
    }

    private function totalDays(Booking $booking): int
    {
        $start = CarbonImmutable::parse($this->date($booking, 'starts_on'), $this->timezone());
        $end = CarbonImmutable::parse($this->date($booking, 'ends_on'), $this->timezone());

        return max(1, (int) $start->diffInDays($end));
    }

    /**
     * Who put the booking into the system: the admin who entered it, else the
     * actor of its first status (the client in the bot, a connected service).
     *
     * @return array{kind: string, name: string|null}
     */
    private function createdBy(Booking $booking): array
    {
        if ($booking->createdByAdmin instanceof User) {
            return ['kind' => 'admin', 'name' => (string) $booking->createdByAdmin->name];
        }
        $first = $booking->statusHistory->sortBy('id')->first();
        if (! $first instanceof BookingStatusHistory) {
            return ['kind' => 'unknown', 'name' => null];
        }

        return ['kind' => (string) $first->getRawOriginal('actor_type'), 'name' => $this->actorName($first)];
    }

    /**
     * Every recorded change of the booking besides status changes (those have
     * their own list): who, when and which fields.
     *
     * @return list<array{id: int, action: string, actor_type: string, actor_name: string|null, fields: list<string>, old: array<string, mixed>, new: array<string, mixed>, created_at: string|null}>
     */
    private function changeLog(Booking $booking): array
    {
        $logs = AuditLog::query()
            ->where('subject_type', Booking::class)
            ->where('subject_id', (string) $booking->public_id)
            ->where('action', '!=', 'booking.status_changed')
            ->orderByDesc('id')
            ->limit(60)
            ->get();
        $admins = User::query()->whereIn('id', $logs->pluck('actor_admin_id')->filter()->unique())->pluck('name', 'id');
        $customers = Customer::query()->whereIn('id', $logs->pluck('actor_customer_id')->filter()->unique())->pluck('name', 'id');
        $services = ServiceApiClient::query()->whereIn('id', $logs->pluck('actor_service_client_id')->filter()->unique())->pluck('name', 'id');
        // Only short, non-personal values are shown as "before → after".
        $shown = ['starts_on', 'ends_on', 'pickup_time', 'return_time', 'completed_at', 'helmets_quantity',
            'delivery_required', 'delivery_start_fee_thb', 'delivery_finish_fee_thb', 'final_total'];

        return array_values($logs->map(function (AuditLog $log) use ($admins, $customers, $services, $shown): array {
            $old = is_array($log->old_values) ? $log->old_values : [];
            $new = is_array($log->new_values) ? $log->new_values : [];
            $fields = [];
            foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $key) {
                if (($old[$key] ?? null) != ($new[$key] ?? null)) {
                    $fields[] = (string) $key;
                }
            }
            $name = match (true) {
                $log->actor_admin_id !== null => $admins->get($log->actor_admin_id),
                $log->actor_customer_id !== null => $customers->get($log->actor_customer_id),
                $log->actor_service_client_id !== null => $services->get($log->actor_service_client_id),
                default => null,
            };
            $pick = function (array $values) use ($shown): array {
                $picked = [];
                foreach ($shown as $key) {
                    if (array_key_exists($key, $values) && (is_scalar($values[$key]) || $values[$key] === null)) {
                        $picked[$key] = $values[$key];
                    }
                }

                return $picked;
            };

            return [
                'id' => (int) $log->id,
                'action' => (string) $log->action,
                'actor_type' => (string) $log->getRawOriginal('actor_type'),
                'actor_name' => $name === null ? null : (string) $name,
                'fields' => $fields,
                'old' => $pick($old),
                'new' => $pick($new),
                'created_at' => $this->dateTime($log->created_at),
            ];
        })->all());
    }

    private function actorName(BookingStatusHistory $history): ?string
    {
        $admin = $history->getRelation('actorAdmin');

        if ($admin instanceof User) {
            return (string) $admin->name;
        }

        $customer = $history->getRelation('actorCustomer');

        if ($customer instanceof Customer) {
            return (string) $customer->name;
        }

        $serviceClient = $history->getRelation('actorServiceClient');

        return $serviceClient instanceof ServiceApiClient ? (string) $serviceClient->name : null;
    }

    private function startsAt(Booking $booking): CarbonImmutable
    {
        return CarbonImmutable::parse(
            $this->date($booking, 'starts_on').' '.($this->time($booking, 'pickup_time') ?? '00:00:00'),
            $this->timezone(),
        );
    }

    private function date(Booking $booking, string $attribute): string
    {
        $value = $booking->getAttribute($attribute);

        return $value instanceof DateTimeInterface
            ? $value->format('Y-m-d')
            : substr((string) $booking->getRawOriginal($attribute), 0, 10);
    }

    private function time(Booking $booking, string $attribute): ?string
    {
        $value = $this->nullableString($booking->getRawOriginal($attribute));

        return $value === null ? null : substr($value, 0, 5);
    }

    private function dateTime(mixed $value): ?string
    {
        return $value instanceof DateTimeInterface
            ? CarbonImmutable::instance($value)->setTimezone($this->timezone())->toIso8601String()
            : null;
    }

    /** Office WhatsApp for the QR on the booking share card: the site setting, else the main number. */
    private function shareWhatsappUrl(): string
    {
        $configured = config('website.contacts.whatsapp');

        return is_string($configured) && preg_match('~^https://wa\.me/[1-9][0-9]{6,14}$~D', $configured) === 1
            ? $configured
            : 'https://wa.me/66971819946';
    }

    private function shareTelegramUrl(): string
    {
        $configured = config('website.contacts.telegram');

        return is_string($configured) && preg_match('~^https://t\.me/[A-Za-z0-9_]{5,32}$~D', $configured) === 1
            ? $configured
            : 'https://t.me/KohPhanganDrive';
    }

    // Main office in Ban Tai, the same pin as the site's contact page.
    private function shareMapsUrl(): string
    {
        $configured = config('website.contacts.maps');

        return is_string($configured) && preg_match('~^https://(www\.google\.com/maps|maps\.app\.goo\.gl|maps\.google\.com)/[^\s<>"]*$~D', $configured) === 1
            ? $configured
            : 'https://maps.google.com/?q=9.7010743,100.0317646';
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private function timezone(): string
    {
        return (string) config('business.timezone', 'Asia/Bangkok');
    }
}
