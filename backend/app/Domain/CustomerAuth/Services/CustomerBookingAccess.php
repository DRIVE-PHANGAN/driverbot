<?php

namespace App\Domain\CustomerAuth\Services;

use App\Domain\CustomerAuth\Exceptions\CustomerAuthException;
use App\Models\Booking;
use App\Models\CustomerAccount;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class CustomerBookingAccess
{
    public function owns(CustomerAccount $account, Booking $booking): bool
    {
        return CustomerAccount::query()->whereKey($account->id)->where('is_active', true)->where('session_version', $account->session_version)->exists()
            && DB::table('customer_account_bookings')->where('customer_account_id', $account->id)
                ->where('booking_id', $booking->id)->exists();
    }

    public function attachNew(CustomerAccount $account, Booking $booking): void
    {
        if ($booking->customer_id !== $account->customer_id) {
            throw new CustomerAuthException;
        }
        $this->attach($account, $booking, 'authenticated_create');
    }

    public function assertReplayAccess(?CustomerAccount $account, Booking $booking): void
    {
        $owner = DB::table('customer_account_bookings')->where('booking_id', $booking->id)->value('customer_account_id');
        if ($owner !== null && ($account === null || (int) $owner !== $account->id)) {
            abort(404);
        }
    }

    public function claim(CustomerAccount $account, string $publicId, string $ownerHash): Booking
    {
        return DB::transaction(function () use ($account, $publicId, $ownerHash): Booking {
            $submission = DB::table('website_booking_requests')->where('owner_hash', $ownerHash)
                ->whereIn('booking_id', Booking::query()->where('public_id', $publicId)->select('id'))->lockForUpdate()->first();
            abort_if($submission === null || $submission->booking_id === null, 404);
            $booking = Booking::query()->whereKey($submission->booking_id)->firstOrFail();
            $this->attach($account, $booking, 'guest_session_claim');

            return $booking;
        }, 3);
    }

    private function attach(CustomerAccount $account, Booking $booking, string $source): void
    {
        try {
            DB::transaction(function () use ($account, $booking, $source): void {
                $current = app(CustomerIdentityService::class)->active($account->id, true);
                if ($current->session_version !== $account->session_version) {
                    throw new CustomerAuthException('customer_sign_in_required', 401);
                }
                DB::table('customer_account_bookings')->insertOrIgnore(['customer_account_id' => $account->id,
                    'booking_id' => $booking->id, 'source' => $source, 'created_at' => now(), 'updated_at' => now()]);
                $owner = DB::table('customer_account_bookings')->where('booking_id', $booking->id)->value('customer_account_id');
                if ((int) $owner !== $account->id) {
                    throw new CustomerAuthException('customer_booking_claim_conflict', 409);
                }
                DB::table('website_booking_requests')->where('booking_id', $booking->id)->update(['customer_account_id' => $account->id]);
            }, 3);
        } catch (QueryException) {
            throw new CustomerAuthException('customer_booking_claim_conflict', 409);
        }
    }
}
