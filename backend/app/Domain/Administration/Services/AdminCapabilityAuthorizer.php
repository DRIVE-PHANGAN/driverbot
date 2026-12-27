<?php

namespace App\Domain\Administration\Services;

use App\Domain\Bookings\Exceptions\BookingException;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AdminCapabilityAuthorizer
{
    /** Always resolve current authority; actor IDs and stale User instances carry no role. */
    public function allows(?int $adminId, string $capability): bool
    {
        $query = User::query();
        if (DB::transactionLevel() > 0) {
            $query->sharedLock();
        }
        $admin = $adminId === null ? null : $query->find($adminId);
        if ($admin === null || ! $admin->is_active || ! in_array($admin->role, ['full_admin', 'booking_reviewer'], true)) {
            return false;
        }
        if ($capability === 'self_security') {
            return true;
        }
        if ($admin->email_verified_at === null) {
            return false;
        }
        // Private owner area: the role alone is not enough, the account needs the explicit flag.
        if ($capability === 'view_finance') {
            return $admin->role === 'full_admin' && $admin->can_view_finance;
        }
        // Deleting data also needs the account flag; partner accounts have it switched off.
        if ($capability === 'delete_records') {
            return $admin->role === 'full_admin' && $admin->can_delete_records;
        }

        return $admin->role === 'full_admin' || in_array($capability, [
            'review_bookings', 'create_bookings', 'quote_for_admin',
            'manual_price_on_create', 'complete_rentals', 'view_timeline', 'maintain_fleet',
        ], true);
    }

    public function assert(?int $adminId, string $capability = 'manage'): void
    {
        if (! $this->allows($adminId, $capability)) {
            throw new BookingException('admin_capability_forbidden', 'This administrator cannot perform this action.', 403);
        }
    }
}
