<?php

namespace App\Hr\Helpdesk;

use App\Hr\LeaveDenied;
use App\Models\HrRequest;
use App\Models\User;
use App\Settings\SettingsStore;
use Illuminate\Support\Str;

/**
 * What a person can raise a request about. HR keeps the list: for each category its name, who handles it (HR or IT),
 * how many office hours a first reply may take and how many working days a resolution may take. A confidential
 * category is always handled by HR. The list is kept in the settings table under `hr_request_categories`.
 */
final class RequestCategories
{
    public const SETTING = 'hr_request_categories';

    public const MAX = 30;

    /** @var list<array{key: string, label: string, handler: string, response_hours: int, resolution_days: int, confidential: bool}> */
    public const DEFAULTS = [
        ['key' => 'payroll_question', 'label' => 'Payroll question', 'handler' => 'hr', 'response_hours' => 8, 'resolution_days' => 3, 'confidential' => false],
        ['key' => 'leave_question', 'label' => 'Leave question', 'handler' => 'hr', 'response_hours' => 8, 'resolution_days' => 2, 'confidential' => false],
        ['key' => 'document_or_letter', 'label' => 'Document or letter', 'handler' => 'hr', 'response_hours' => 8, 'resolution_days' => 3, 'confidential' => false],
        ['key' => 'insurance_or_medical', 'label' => 'Insurance or medical', 'handler' => 'hr', 'response_hours' => 8, 'resolution_days' => 5, 'confidential' => false],
        ['key' => 'visa_or_immigration', 'label' => 'Visa or immigration', 'handler' => 'hr', 'response_hours' => 8, 'resolution_days' => 5, 'confidential' => false],
        ['key' => 'it_access_or_equipment', 'label' => 'IT access or equipment', 'handler' => 'it', 'response_hours' => 4, 'resolution_days' => 2, 'confidential' => false],
        ['key' => 'complaint_or_concern', 'label' => 'Complaint or concern', 'handler' => 'hr', 'response_hours' => 4, 'resolution_days' => 5, 'confidential' => true],
        ['key' => 'other', 'label' => 'Other', 'handler' => 'hr', 'response_hours' => 8, 'resolution_days' => 5, 'confidential' => false],
    ];

    public function __construct(private readonly SettingsStore $settings) {}

    /**
     * @return list<array{key: string, label: string, handler: string, response_hours: int, resolution_days: int, confidential: bool}>
     */
    public function all(): array
    {
        $stored = $this->settings->get(self::SETTING);

        if (! is_array($stored) || $stored === []) {
            return self::DEFAULTS;
        }

        $categories = [];

        foreach ($stored as $row) {
            if (is_array($row) && trim((string) ($row['key'] ?? '')) !== '' && trim((string) ($row['label'] ?? '')) !== '') {
                $categories[] = self::shape($row);
            }
        }

        return $categories === [] ? self::DEFAULTS : $categories;
    }

    /**
     * @return array{key: string, label: string, handler: string, response_hours: int, resolution_days: int, confidential: bool}|null
     */
    public function find(string $key): ?array
    {
        foreach ($this->all() as $category) {
            if ($category['key'] === $key) {
                return $category;
            }
        }

        return null;
    }

    /**
     * Replaces the list. A row without a name is dropped; a row keeps its key, so renaming a category does not lose
     * the requests already raised under it.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{key: string, label: string, handler: string, response_hours: int, resolution_days: int, confidential: bool}>
     *
     * @throws LeaveDenied when the list is empty, too long or names a category twice
     */
    public function save(array $rows, User $actor): array
    {
        $categories = [];

        foreach ($rows as $row) {
            $label = trim((string) ($row['label'] ?? ''));
            if ($label === '') {
                continue;
            }

            $key = trim((string) ($row['key'] ?? '')) ?: Str::slug($label, '_');
            $key = mb_substr($key === '' ? 'category_'.(count($categories) + 1) : $key, 0, 60);

            if (isset($categories[$key])) {
                throw new LeaveDenied("\"{$label}\" is listed twice. Give each category its own name.");
            }

            $categories[$key] = self::shape(['key' => $key] + $row);
        }

        if ($categories === []) {
            throw new LeaveDenied('Keep at least one category, or people cannot raise a request.');
        }

        if (count($categories) > self::MAX) {
            throw new LeaveDenied('Keep at most '.self::MAX.' categories.');
        }

        $categories = array_values($categories);
        $this->settings->set(self::SETTING, $categories, $actor);

        return $categories;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{key: string, label: string, handler: string, response_hours: int, resolution_days: int, confidential: bool}
     */
    private static function shape(array $row): array
    {
        $confidential = filter_var($row['confidential'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return [
            'key' => (string) $row['key'],
            'label' => mb_substr(trim((string) $row['label']), 0, 80),
            'handler' => $confidential || ($row['handler'] ?? '') !== HrRequest::QUEUE_IT ? HrRequest::QUEUE_HR : HrRequest::QUEUE_IT,
            'response_hours' => max(1, min(200, (int) ($row['response_hours'] ?? 8))),
            'resolution_days' => max(1, min(60, (int) ($row['resolution_days'] ?? 5))),
            'confidential' => $confidential,
        ];
    }
}
