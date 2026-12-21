<?php

namespace App\Hr\Travel;

use Carbon\CarbonInterface;
use Illuminate\Container\Attributes\Bind;

/**
 * Where expense claims get their exchange rates and the currencies an expense may be entered in. By default the UAE
 * Central Bank's published rates (CentralBankExchangeRates); a deployment can bind its own source in a service
 * provider, and that binding wins over this default.
 */
#[Bind(CentralBankExchangeRates::class)]
interface ExchangeRates
{
    /** Units of $to for one unit of $from, on a day (today when none is given), or null when there is no rate. */
    public function rate(string $from, string $to, ?CarbonInterface $on = null): ?float;

    /**
     * The currencies an expense may be entered in, besides the person's own.
     *
     * @return list<string>
     */
    public function currencies(): array;

    /** How the rates are labelled on a claim, such as "UAE Central Bank, 11 Dec 2026". */
    public function label(): string;
}
