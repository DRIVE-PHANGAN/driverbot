<?php

namespace App\Domain\Customers\Services;

use Giggsey\Locale\Locale;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

class PhoneNumberService
{
    /** Signed provider phone claims are international, never inferred from a UI country. */
    public function normalizeInternational(string $value): ?string
    {
        $value = trim($value);
        if (preg_match('/^\+?[1-9][0-9]{1,14}$/D', $value) !== 1) {
            return null;
        }
        $util = PhoneNumberUtil::getInstance();
        try {
            $number = $util->parse('+'.ltrim($value, '+'), null);
        } catch (NumberParseException) {
            return null;
        }
        if (! $util->isValidNumber($number) || $number->hasExtension()) {
            return null;
        }

        return $util->format($number, PhoneNumberFormat::E164);
    }

    public function supportedCountry(string $country): bool
    {
        return in_array(strtoupper(trim($country)), PhoneNumberUtil::getInstance()->getSupportedRegions(), true);
    }

    public function normalize(string $value, string $country): ?string
    {
        $country = strtoupper(trim($country));
        if (! $this->supportedCountry($country) || trim($value) === '' || mb_strlen($value) > 80) {
            return null;
        }
        $util = PhoneNumberUtil::getInstance();
        try {
            $number = $util->parse(trim($value), $country);
        } catch (NumberParseException) {
            return null;
        }
        if (! $util->isValidNumber($number) || $number->hasExtension()) {
            return null;
        }

        return $util->format($number, PhoneNumberFormat::E164);
    }

    /** @return list<array{iso2: string, dial_code: string, label: string}> */
    public function countries(string $locale = 'en'): array
    {
        $util = PhoneNumberUtil::getInstance();
        $countries = [];
        foreach ($util->getSupportedRegions() as $region) {
            $label = Locale::getDisplayRegion('und-'.$region, $locale);
            $countries[] = ['iso2' => $region, 'dial_code' => '+'.$util->getCountryCodeForRegion($region), 'label' => $label ?: $region];
        }
        usort($countries, fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));

        return $countries;
    }
}
