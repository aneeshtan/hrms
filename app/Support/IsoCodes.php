<?php

namespace App\Support;

use ResourceBundle;

/**
 * ISO 4217 currency and ISO 3166-1 alpha-2 country codes from the ICU data shipped with PHP intl.
 */
final class IsoCodes
{
    /** @var array<string, true>|null */
    private static ?array $currencies = null;

    /** @var array<string, true>|null */
    private static ?array $countries = null;

    /** @var array<string, string>|null */
    private static ?array $countryNames = null;

    public static function isCurrency(string $code): bool
    {
        if (self::$currencies === null) {
            self::$currencies = [];

            foreach (ResourceBundle::create('en', 'ICUDATA-curr')['Currencies'] as $currency => $names) {
                if (preg_match('/^[A-Z]{3}$/', (string) $currency) === 1) {
                    self::$currencies[(string) $currency] = true;
                }
            }
        }

        return isset(self::$currencies[$code]);
    }

    public static function isCountry(string $code): bool
    {
        self::$countries ??= array_fill_keys(array_keys(self::countries()), true);

        return isset(self::$countries[$code]);
    }

    /**
     * Every ISO 3166-1 alpha-2 country with its English name, in name order.
     *
     * @return array<string, string>
     */
    public static function countries(): array
    {
        if (self::$countryNames === null) {
            self::$countryNames = [];

            foreach (ResourceBundle::create('en', 'ICUDATA-region')['Countries'] as $country => $name) {
                // Two-letter regions only; ICU also lists numeric areas and pseudo-regions such as "ZZ".
                if (preg_match('/^[A-Z]{2}$/', (string) $country) === 1 && ! in_array($country, ['ZZ', 'EU', 'EZ', 'UN', 'QO'], true)) {
                    self::$countryNames[(string) $country] = (string) $name;
                }
            }

            asort(self::$countryNames, SORT_NATURAL | SORT_FLAG_CASE);
        }

        return self::$countryNames;
    }
}
