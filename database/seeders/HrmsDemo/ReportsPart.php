<?php

namespace Database\Seeders\HrmsDemo;

use App\Hr\Reports\Builder\Audience;
use App\Hr\Reports\Builder\Catalogue;
use App\Hr\Reports\Builder\ReportDefinition;
use App\Hr\Reports\Builder\SavedReports;
use App\Models\HrSavedReport;
use App\Models\User;

/**
 * The reports HR has built and saved over the year: the group HR director's leave by department, pinned to their
 * dashboard and shared; the UAE HR manager's documents expiring in the next 90 days, sent to them every Monday; and
 * the Riyadh HR manager's headcount by department, pinned. Each is saved through the service people use, as its owner.
 */
final class ReportsPart
{
    public function __construct(private readonly Demo $demo) {}

    public function run(): void
    {
        $demo = $this->demo;
        $year = $demo->today->year;

        $chief = $demo->persona('chief');
        $leave = $this->save($chief, 'Leave days by department this year', true, [
            'dataset' => 'leave_requests', 'columns' => ['name', 'company', 'department', 'leave_type', 'starts_on', 'days'],
            'date_from' => $year.'-01-01', 'date_to' => $year.'-12-31', 'status' => 'approved',
            'group_by' => 'department', 'aggregate' => 'sum', 'aggregate_column' => 'days', 'sort' => '_value', 'direction' => 'desc',
        ]);
        app(SavedReports::class)->pin($leave, true, $chief);

        $country = $demo->persona('country');
        $documents = $this->save($country, 'Documents expiring in the next 90 days', true, [
            'dataset' => 'documents', 'columns' => ['name', 'company', 'document_kind', 'expires_on', 'days_to_expiry'],
            'conditions' => [['column' => 'days_to_expiry', 'op' => 'gte', 'value' => '0'], ['column' => 'days_to_expiry', 'op' => 'lte', 'value' => '90']],
            'sort' => 'expires_on', 'direction' => 'asc',
        ]);
        app(SavedReports::class)->schedule($documents, ['frequency' => 'weekly', 'day' => 1, 'format' => 'xlsx'], $country, $demo->today);

        $company = $demo->persona('company');
        $headcount = $this->save($company, 'Headcount by department', false, [
            'dataset' => 'people', 'columns' => ['employee_no', 'name', 'department', 'designation', 'joined_on'],
            'status' => 'employed', 'group_by' => 'department', 'sort' => '_count', 'direction' => 'desc',
        ]);
        app(SavedReports::class)->pin($headcount, true, $company);
    }

    /**
     * Saves one report as its owner, checked against what the owner may see.
     *
     * @param  array<string, mixed>  $input
     */
    private function save(User $owner, string $name, bool $shared, array $input): HrSavedReport
    {
        $definition = ReportDefinition::parse($input, app(Catalogue::class), Audience::for($owner));

        return app(SavedReports::class)->save($definition, $name, $shared, $owner);
    }
}
