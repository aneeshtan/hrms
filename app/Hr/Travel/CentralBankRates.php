<?php

namespace App\Hr\Travel;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * The official exchange rates the Central Bank of the UAE publishes every working day, as dirhams for one unit of each
 * currency. A rate between two other currencies is crossed through the dirham, so EUR to USD is the AED for one euro
 * divided by the AED for one dollar.
 *
 * The rates are kept in the cache and refreshed when they are more than six hours old, on first use
 * (hr.fx.central_bank_on_demand). When the Central Bank cannot be reached, the last rates it published are used.
 */
final class CentralBankRates
{
    /** The UAE dirham is pegged to the US dollar at this rate: a fact, not a market rate. */
    public const AED_PER_USD = 3.6725;

    public const SOURCE = 'UAE Central Bank';

    private const URL = 'https://centralbank.ae/umbraco/Surface/Exchange/GetExchangeRateAllCurrency';

    private const CACHE_KEY = 'fx:central-bank-rates';

    /** Set after a failed download, so a save does not wait on an unreachable Central Bank again for a while. */
    private const FAILED_KEY = 'fx:central-bank-rates:failed';

    private const STALE_AFTER_HOURS = 6;

    /** The Central Bank's currency names, lower case, for the currencies an expense can use. */
    private const NAMES = [
        'us dollar' => 'USD', 'euro' => 'EUR', 'gb pound' => 'GBP', 'british pound' => 'GBP', 'saudi riyal' => 'SAR',
        'qatari riyal' => 'QAR', 'kuwaiti dinar' => 'KWD', 'bahrani dinar' => 'BHD', 'bahraini dinar' => 'BHD',
        'omani rial' => 'OMR', 'chinese yuan' => 'CNY', 'japanese yen' => 'JPY', 'indian rupee' => 'INR',
        'swiss franc' => 'CHF', 'canadian dollar' => 'CAD', 'australian dollar' => 'AUD', 'singapore dollar' => 'SGD',
        'hongkong dollar' => 'HKD', 'hong kong dollar' => 'HKD', 'south africa rand' => 'ZAR', 'south african rand' => 'ZAR',
        'turkish lira' => 'TRY',
    ];

    /**
     * The rates as last downloaded, without contacting the Central Bank.
     *
     * @return array{date: string, fetched_at: string, aed_per: array<string, float>}|null
     */
    public function cached(): ?array
    {
        $rates = Cache::get(self::CACHE_KEY);

        return is_array($rates) && is_array($rates['aed_per'] ?? null) && $rates['aed_per'] !== [] ? $rates : null;
    }

    /**
     * The rates, downloaded again when they are old. Never throws: without any rates it returns null.
     *
     * @return array{date: string, fetched_at: string, aed_per: array<string, float>}|null
     */
    public function current(): ?array
    {
        $cached = $this->cached();
        $fresh = $cached !== null && Carbon::parse($cached['fetched_at'])->gt(now()->subHours(self::STALE_AFTER_HOURS));
        if ($fresh || Cache::has(self::FAILED_KEY) || ! config('hr.fx.central_bank_on_demand', true)) {
            return $cached;
        }

        try {
            return $this->refresh();
        } catch (Throwable $exception) {
            report($exception);
            Cache::put(self::FAILED_KEY, true, now()->addMinutes(30));

            return $cached;
        }
    }

    /**
     * Downloads today's rates from the Central Bank and keeps them.
     *
     * @return array{date: string, fetched_at: string, aed_per: array<string, float>}
     */
    public function refresh(): array
    {
        $response = Http::timeout(8)->withUserAgent('Mozilla/5.0 (compatible; HRMS exchange rates)')->get(self::URL);
        if (! $response->successful()) {
            throw new RuntimeException('The Central Bank exchange rates could not be downloaded ('.$response->status().').');
        }

        $rates = self::parse($response->body());
        $rates['fetched_at'] = now()->toIso8601String();
        Cache::forever(self::CACHE_KEY, $rates);
        Cache::forget(self::FAILED_KEY);

        return $rates;
    }

    /**
     * Units of $to for one unit of $from at the Central Bank's rates, or null when it publishes no rate for either.
     * USD and AED always use the fixed peg.
     */
    public function rate(string $from, string $to): ?float
    {
        $from = strtoupper($from);
        $to = strtoupper($to);
        if ($from === $to) {
            return 1.0;
        }

        $aedPer = ($this->current()['aed_per'] ?? []) + ['AED' => 1.0];
        $aedPer['USD'] = self::AED_PER_USD;
        if (! isset($aedPer[$from], $aedPer[$to]) || $aedPer[$to] <= 0) {
            return null;
        }

        return round($aedPer[$from] / $aedPer[$to], 8);
    }

    /** How a rate from the Central Bank is labelled, such as "UAE Central Bank, 11 Dec 2026". */
    public function label(): string
    {
        $date = $this->cached()['date'] ?? '';

        return self::SOURCE.($date !== '' ? ', '.Carbon::parse($date)->format('j M Y') : '');
    }

    /**
     * The rates for the page, as dirhams for one unit, with the date the Central Bank published them.
     *
     * @return array{source: string, date: string, aed_per: array<string, float>}|null
     */
    public function forPage(): ?array
    {
        $rates = $this->cached();

        return $rates === null ? null : ['source' => self::SOURCE, 'date' => $rates['date'], 'aed_per' => $rates['aed_per']];
    }

    /**
     * The Central Bank's rates page: a table of currency names and dirhams per unit, under a "Last updated" date.
     *
     * @return array{date: string, aed_per: array<string, float>}
     */
    public static function parse(string $html): array
    {
        $aedPer = [];
        preg_match_all('/<tr>\s*<td[^>]*>[^<]*<\/td>\s*<td[^>]*>([^<]+)<\/td>\s*<td[^>]*>\s*([0-9.]+)\s*<\/td>/i', $html, $rows, PREG_SET_ORDER);
        foreach ($rows as [, $name, $rate]) {
            $code = self::NAMES[mb_strtolower(trim(preg_replace('/\s+/', ' ', html_entity_decode($name)) ?? ''))] ?? null;
            if ($code !== null && ! isset($aedPer[$code]) && (float) $rate > 0) {
                $aedPer[$code] = (float) $rate;
            }
        }
        if (count($aedPer) < 5) {
            throw new RuntimeException('The Central Bank exchange rates page did not list the expected currencies.');
        }
        ksort($aedPer);

        $date = now()->toDateString();
        if (preg_match('/Last updated:\s*(?:<[^>]+>\s*)*([A-Za-z]+day\s+\d{1,2}\s+[A-Za-z]+\s+\d{4})/i', $html, $updated) === 1) {
            try {
                $date = Carbon::parse($updated[1])->toDateString();
            } catch (Throwable) {
                // The download date stands in for a date the page writes differently.
            }
        }

        return ['date' => $date, 'aed_per' => $aedPer];
    }
}
