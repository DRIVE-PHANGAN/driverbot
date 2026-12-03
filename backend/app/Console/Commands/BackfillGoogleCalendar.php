<?php

namespace App\Console\Commands;

use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Services\PendingRequestPolicy;
use App\Domain\Integrations\GoogleCalendar\Services\GoogleCalendarBookingSyncService;
use App\Domain\Integrations\GoogleCalendar\Services\GoogleCalendarIntegrationState;
use App\Domain\Shared\Enums\ActorType;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\GoogleCalendarOutbox;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Queues local desired state only. It never calls Google. Production execution needs separate authorization. */
class BackfillGoogleCalendar extends Command
{
    protected $signature = 'google-calendar:backfill
        {--scope=eligible : eligible future/current and all Active, deferred unbound, or mapped current-state repair}
        {--after-id=0 : Resume after this internal booking ID; keep scope/date bounds unchanged}
        {--from= : Optional inclusive interval-overlap lower bound YYYY-MM-DD}
        {--through= : Optional inclusive interval-overlap upper bound YYYY-MM-DD}
        {--limit=100 : Explicit maximum bookings in this batch, at most 1000}
        {--apply : Queue operations; default is read-only dry run}
        {--confirm= : Required literal QUEUE_GOOGLE_CALENDAR_BACKFILL with --apply}';

    protected $description = 'Preview or explicitly queue an audited, idempotent Google Calendar initial/deferred backfill';

    public function handle(GoogleCalendarBookingSyncService $sync, GoogleCalendarIntegrationState $state): int
    {
        $scope = $this->option('scope');
        $afterId = $this->option('after-id');
        $from = $this->option('from');
        $through = $this->option('through');
        if (($from !== null && ! is_string($from)) || ($through !== null && ! is_string($through))) {
            $this->error('Date bounds must be real YYYY-MM-DD dates.');

            return self::FAILURE;
        }
        foreach ([$from, $through] as $date) {
            if ($date !== null && (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
                || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)))) {
                $this->error('Date bounds must be real YYYY-MM-DD dates.');

                return self::FAILURE;
            }
        }
        if (! is_string($scope) || ! in_array($scope, ['eligible', 'deferred', 'mapped'], true) || ($from !== null && $through !== null && $from > $through)
            || (! is_string($afterId) && ! is_int($afterId)) || ! ctype_digit((string) $afterId)) {
            $this->error('Invalid scope or reversed date bounds.');

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        if ($apply && ($this->option('confirm') !== 'QUEUE_GOOGLE_CALENDAR_BACKFILL' || ! $state->canProcess())) {
            $this->error('Apply requires explicit confirmation and healthy enabled configuration. No work was queued.');

            return self::FAILURE;
        }
        $query = Booking::query()->where('id', '>', (int) $afterId)->orderBy('id');
        $state->restrictBookings($query);
        if ($scope === 'deferred') {
            $query->whereHas('googleCalendarEvents', fn ($q) => $q->whereNull('calendar_id'));
        } elseif ($scope === 'mapped') {
            $query->whereHas('googleCalendarEvents', fn ($q) => $q->whereNotNull('calendar_id'));
        } else {
            $query->whereIn('status', [BookingStatus::Pending->value, BookingStatus::Approved->value, BookingStatus::Active->value]);
        }
        if ($from !== null) {
            $query->whereDate('ends_on', '>=', $from);
        }
        if ($through !== null) {
            $query->whereDate('starts_on', '<=', $through);
        }
        $limit = min(1000, max(1, (int) $this->option('limit')));
        $rows = [];
        $queued = 0;
        $unchanged = 0;
        $cursor = (int) $afterId;
        $today = CarbonImmutable::now('Asia/Bangkok')->toDateString();
        foreach ($query->cursor() as $booking) {
            $cursor = (int) $booking->id;
            $reason = $scope === 'eligible' ? $this->reason($booking, $today) : $scope.'_current_state';
            if ($reason === null) {
                continue;
            }
            $rows[] = [$booking->id, $booking->public_id, $booking->bookingStatus()->value, $booking->starts_on->format('Y-m-d'),
                $booking->ends_on->format('Y-m-d'), $scope, $reason];
            if ($apply) {
                DB::transaction(function () use ($booking, $scope, $today, $sync, $from, $through, &$queued, &$unchanged): void {
                    $locked = Booking::query()->lockForUpdate()->findOrFail($booking->id);
                    if (($from !== null && $locked->ends_on->format('Y-m-d') < $from)
                        || ($through !== null && $locked->starts_on->format('Y-m-d') > $through)) {
                        return;
                    }
                    if ($scope === 'eligible' && $this->reason($locked, $today) === null) {
                        return;
                    }
                    if ($scope === 'deferred' && ! $locked->googleCalendarEvents()->whereNull('calendar_id')->exists()) {
                        return;
                    }
                    if ($scope === 'mapped' && ! $locked->googleCalendarEvents()->whereNotNull('calendar_id')->exists()) {
                        return;
                    }
                    // Idempotency follows current state and details, not the invocation time.
                    $key = 'backfill:v1:'.hash('sha256', json_encode([$locked->public_id, $locked->status, $locked->starts_on,
                        $locked->ends_on, $locked->pickup_time, $locked->return_time, $locked->details_version, $locked->contact_name], JSON_THROW_ON_ERROR));
                    $before = GoogleCalendarOutbox::query()->where('booking_id', $locked->id)->count();
                    $sync->recordStatusChange($locked, null, $locked->bookingStatus(), $key);
                    $created = GoogleCalendarOutbox::query()->where('booking_id', $locked->id)->count() - $before;
                    if ($created === 0) {
                        $unchanged++;

                        return;
                    }
                    AuditLog::query()->create(['actor_type' => ActorType::System, 'subject_type' => Booking::class,
                        'subject_id' => $locked->public_id, 'action' => 'google_calendar.backfill_queued',
                        'new_values' => ['scope' => $scope, 'idempotency_key' => $key, 'created_operations' => $created], 'request_id' => (string) Str::uuid(), 'created_at' => now()]);
                    $queued++;
                }, 3);
            }
            if (count($rows) >= $limit) {
                break;
            }
        }
        $this->info(($apply ? 'APPLY (local queue only)' : 'DRY RUN (no writes)').'; Asia/Bangkok; bounds use interval overlap; limit='.$limit);
        $this->table(['Cursor ID', 'Booking ID', 'Status', 'Pickup', 'Return', 'Scope', 'Reason'], $rows);
        $hasMore = (clone $query)->where('id', '>', $cursor)->exists();
        $this->info(count($rows).' selected; '.$queued.' changed bookings queued; '.$unchanged.' unchanged. No Google request was performed.');
        $this->line('next_cursor='.$cursor.' has_more='.($hasMore ? 'true' : 'false').'; resume with identical scope/date bounds and --after-id='.$cursor);

        return self::SUCCESS;
    }

    private function reason(Booking $booking, string $today): ?string
    {
        if ($booking->bookingStatus() === BookingStatus::Active) {
            return $booking->ends_on->format('Y-m-d') < $today ? 'overdue_active' : 'active';
        }
        if ($booking->ends_on->format('Y-m-d') < $today) {
            return null;
        }
        if ($booking->bookingStatus() === BookingStatus::Approved) {
            return 'approved_current_or_future';
        }
        if ($booking->bookingStatus() !== BookingStatus::Pending) {
            return null;
        }
        $deadline = $booking->pendingExpiresAt() ?? app(PendingRequestPolicy::class)->deadline(
            $booking->submittedAt() ?? $booking->created_at, $booking->starts_on->format('Y-m-d'), $booking->pickup_time);

        return $deadline->isFuture() ? 'pending_awaiting_confirmation' : null;
    }
}
