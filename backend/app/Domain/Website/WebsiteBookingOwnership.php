<?php

namespace App\Domain\Website;

use App\Models\Booking;
use App\Models\CustomerAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class WebsiteBookingOwnership
{
    public function assertOwns(Request $request, Booking $booking, bool $lock = false): void
    {
        $submissionQuery = DB::table('website_booking_requests')->where('booking_id', $booking->id);
        $submission = ($lock ? $submissionQuery->lockForUpdate() : $submissionQuery)->first();
        $linkQuery = DB::table('customer_account_bookings')->where('booking_id', $booking->id);
        $link = ($lock ? $linkQuery->lockForUpdate() : $linkQuery)->first();
        // Check both ownership records. A missing/inconsistent link cannot reopen
        // account-owned data to a retained guest cookie.
        $ownerIds = array_filter([$link?->customer_account_id, $submission?->customer_account_id], fn ($id): bool => $id !== null);
        if ($ownerIds !== []) {
            $account = config('customer_auth.enabled') ? Auth::guard('customer_web')->user() : null;
            abort_unless($account instanceof CustomerAccount
                && (int) $request->session()->get('customer_session_version', -1) === $account->session_version, 404);
            $accountQuery = CustomerAccount::query()->whereKey($account->id)->where('is_active', true)->where('session_version', $account->session_version);
            abort_unless(($lock ? $accountQuery->lockForUpdate() : $accountQuery)->exists(), 404);
            foreach ($ownerIds as $ownerId) {
                abort_unless((int) $ownerId === $account->id, 404);
            }
            abort_unless($link !== null, 404);

            return;
        }
        $owner = $request->session()->get('website_owner');
        abort_unless($submission !== null && is_string($owner) && $owner !== ''
            && hash_equals((string) $submission->owner_hash, hash('sha256', $owner)), 404);
    }
}
