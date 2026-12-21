<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The UAE's official public holidays from December 2026 through 2027, so leave and attendance count them from the
 * start. Fixed-date holidays are confirmed. Islamic holidays follow the moon and are announced by the government a few
 * days ahead, so they go in as drafts on their expected dates: HR moves any that differ on Leave rules and confirms
 * the year. A date HR has already entered is left as it is.
 */
return new class extends Migration
{
    /** @var list<array{0: string, 1: string, 2: string}> date, name, status */
    private const HOLIDAYS = [
        ['2026-12-01', 'Commemoration Day', 'confirmed'],
        ['2026-12-02', 'National Day', 'confirmed'],
        ['2026-12-03', 'National Day', 'confirmed'],
        ['2027-01-01', 'New Year\'s Day', 'confirmed'],
        ['2027-03-08', 'Eid al-Fitr holiday (expected date)', 'draft'],
        ['2027-03-09', 'Eid al-Fitr holiday (expected date)', 'draft'],
        ['2027-03-10', 'Eid al-Fitr (expected date)', 'draft'],
        ['2027-03-11', 'Eid al-Fitr holiday (expected date)', 'draft'],
        ['2027-03-12', 'Eid al-Fitr holiday (expected date)', 'draft'],
        ['2027-05-16', 'Arafat Day (expected date)', 'draft'],
        ['2027-05-17', 'Eid al-Adha (expected date)', 'draft'],
        ['2027-05-18', 'Eid al-Adha holiday (expected date)', 'draft'],
        ['2027-05-19', 'Eid al-Adha holiday (expected date)', 'draft'],
        ['2027-06-06', 'Islamic New Year (expected date)', 'draft'],
        ['2027-08-15', 'Prophet Muhammad\'s Birthday (expected date)', 'draft'],
        ['2027-12-01', 'Commemoration Day', 'confirmed'],
        ['2027-12-02', 'National Day', 'confirmed'],
        ['2027-12-03', 'National Day', 'confirmed'],
    ];

    public function up(): void
    {
        $now = now();

        DB::table('hr_holidays')->insertOrIgnore(array_map(fn (array $holiday): array => [
            'country' => 'AE',
            'date' => $holiday[0],
            'name' => $holiday[1],
            'status' => $holiday[2],
            'created_at' => $now,
            'updated_at' => $now,
        ], self::HOLIDAYS));
    }

    public function down(): void
    {
        foreach (self::HOLIDAYS as [$date, $name]) {
            DB::table('hr_holidays')->where('country', 'AE')->where('date', $date)->where('name', $name)->delete();
        }
    }
};
