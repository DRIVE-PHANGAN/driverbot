<?php

namespace App\Domain\Customers\Services;

use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Customers\Enums\ContactType;
use App\Models\Customer;

class ManualCustomerService
{
    public const PLACEHOLDER_NAME = 'Клиент по ссылке (Link customer)';

    private const DETAILS_VIA_LINK = 'details_via_link';

    public function resolve(
        ?int $customerId,
        ?string $name,
        ?string $phone = null,
        ?string $telegramUsername = null,
    ): Customer {
        if ($customerId !== null) {
            $customer = Customer::query()->find($customerId);

            if (! $customer instanceof Customer) {
                throw new BookingException('customer_not_found', 'Customer was not found.', 404);
            }

            return $customer;
        }

        $name = trim((string) $name);

        if ($name === '') {
            throw new BookingException('customer_name_required', 'Customer name is required.', 422);
        }

        $customer = Customer::query()->create([
            'name' => $name,
            'locale' => 'en',
        ]);

        $this->addContact($customer, ContactType::Phone, $phone);
        $this->addContact($customer, ContactType::TelegramUsername, $telegramUsername);

        return $customer;
    }

    /**
     * A customer the team does not know yet: the booking link asks them for their name and
     * phone (BookingOfferController). The placeholder name shows in the admin until then.
     */
    public function placeholder(): Customer
    {
        return Customer::query()->create([
            'name' => self::PLACEHOLDER_NAME,
            'locale' => 'en',
            'private_data' => ['name_completed' => false, self::DETAILS_VIA_LINK => true],
        ]);
    }

    public static function awaitsDetails(Customer $customer): bool
    {
        $private = $customer->privateData();

        return ($private[self::DETAILS_VIA_LINK] ?? false) === true && ($private['name_completed'] ?? true) === false;
    }

    /** The customer filled in the booking link: their name and contacts replace the placeholder. */
    public function completeFromLink(Customer $customer, string $name, string $phone, ?string $telegramUsername): void
    {
        $customer->name = trim($name);
        $customer->replacePrivateData([...$customer->privateData(), 'name_completed' => true]);
        $customer->save();
        $this->addContact($customer, ContactType::Phone, $phone);
        $this->addContact($customer, ContactType::TelegramUsername, $telegramUsername);
    }

    private function addContact(Customer $customer, ContactType $type, ?string $value): void
    {
        $value = trim((string) $value);

        if ($value === '') {
            return;
        }

        $normalized = match ($type) {
            ContactType::Phone => $this->normalizePhone($value),
            ContactType::TelegramUsername => mb_strtolower(ltrim($value, '@')),
            default => mb_strtolower($value),
        };

        $customer->contacts()->create([
            'type' => $type,
            'value' => $type === ContactType::TelegramUsername ? '@'.ltrim($value, '@') : $value,
            'normalized_value' => $normalized,
            'is_primary' => true,
        ]);
    }

    private function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        return str_starts_with(trim($phone), '+') ? "+{$digits}" : $digits;
    }
}
