<?php

namespace App\Hr\Travel;

use Carbon\CarbonInterface;

/**
 * The default exchange rates for expense claims: the UAE Central Bank's latest published rates (the day asked for is
 * not used; the Central Bank keeps only its latest table) and the currencies it publishes that a claim can use.
 */
final class CentralBankExchangeRates implements ExchangeRates
{
    /** The currencies a claim can use. */
    public const CURRENCIES = ['USD', 'AED', 'EUR', 'GBP', 'SAR', 'QAR', 'KWD', 'BHD', 'OMR', 'CNY', 'JPY', 'INR', 'CHF', 'CAD', 'AUD', 'SGD', 'HKD', 'ZAR', 'TRY'];

    public function __construct(private readonly CentralBankRates $rates) {}

    public function rate(string $from, string $to, ?CarbonInterface $on = null): ?float
    {
        return $this->rates->rate($from, $to);
    }

    /** @return list<string> */
    public function currencies(): array
    {
        return self::CURRENCIES;
    }

    public function label(): string
    {
        return $this->rates->label();
    }
}
