<?php

namespace App\Domain\CustomerAuth\Services;

use App\Domain\CustomerAuth\Exceptions\CustomerAuthException;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\CustomerAccountIdentity;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class CustomerIdentityService
{
    /** @param array{provider:string,issuer:string,subject:string,name:string,email:?string,phone_e164:?string} $identity */
    public function resolve(array $identity, string $locale, ?CustomerAccount $linkAccount = null): CustomerAccount
    {
        $retried = false;
        while (true) {
            try {
                return DB::transaction(function () use ($identity, $locale, $linkAccount): CustomerAccount {
                    $existing = CustomerAccountIdentity::query()->where('provider', $identity['provider'])
                        ->where('issuer', $identity['issuer'])->where('subject', $identity['subject'])->lockForUpdate()->first();
                    $account = $linkAccount === null ? null : $this->active($linkAccount->id, true);
                    if ($account !== null && $account->session_version !== $linkAccount->session_version) {
                        throw new CustomerAuthException('customer_sign_in_required', 401);
                    }
                    if ($existing !== null) {
                        if ($account !== null && $existing->customer_account_id !== $account->id) {
                            throw new CustomerAuthException('customer_identity_conflict', 409);
                        }
                        // Proof describes the latest signed login only. A changed,
                        // missing or unverified phone must not inherit old evidence.
                        $existing->forceFill(['email' => $identity['email'], 'phone_e164' => $identity['phone_e164'],
                            'phone_verified_at' => $identity['phone_e164'] === null ? null : now()])->save();

                        return $account ?? $this->active((int) $existing->customer_account_id, true);
                    }
                    if ($account !== null && $account->identities()->where('provider', $identity['provider'])->exists()) {
                        throw new CustomerAuthException('customer_identity_conflict', 409);
                    }
                    if ($account === null) {
                        // Neither email, phone, username nor a legacy bot identity
                        // is an account lookup/merge key.
                        $customer = Customer::query()->create(['name' => $identity['name'], 'locale' => $locale]);
                        $account = CustomerAccount::query()->create(['customer_id' => $customer->id]);
                    }
                    $account->identities()->create([
                        'provider' => $identity['provider'], 'issuer' => $identity['issuer'], 'subject' => $identity['subject'],
                        'email' => $identity['email'], 'phone_e164' => $identity['phone_e164'],
                        'phone_verified_at' => $identity['phone_e164'] === null ? null : now(),
                    ]);

                    return $account;
                }, 3);
            } catch (QueryException $exception) {
                if (! in_array((string) $exception->getCode(), ['23000', '23505'], true) || $retried) {
                    throw new CustomerAuthException('customer_identity_conflict', 409);
                }
                // Concurrent first logins converge through the unique issuer/subject.
                // A losing transaction has rolled back its provisional customer.
                $retried = true;
            }
        }
    }

    public function active(int $id, bool $lock = false): CustomerAccount
    {
        $query = CustomerAccount::query()->whereKey($id);
        if ($lock) {
            $query->lockForUpdate();
        }
        $account = $query->first();
        if ($account === null || ! $account->is_active) {
            throw new CustomerAuthException('customer_sign_in_required', 401);
        }

        return $account;
    }
}
