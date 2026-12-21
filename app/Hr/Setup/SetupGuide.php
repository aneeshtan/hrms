<?php

namespace App\Hr\Setup;

use App\Auth\Role;
use App\Hr\Attendance\AttendanceSettings;
use App\Hr\Attendance\DoorStart;
use App\Hr\Checklists;
use App\Hr\Exits\ExitRules;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Reports\BulkUpload;
use App\Hr\Rewards\CsvSheet;
use App\Models\EmployeeDocument;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrAppraisalCycle;
use App\Models\HrAttendanceImport;
use App\Models\HrCompany;
use App\Models\HrCourse;
use App\Models\HrGrade;
use App\Models\HrHoliday;
use App\Models\HrLeaveImport;
use App\Models\HrPayrollRun;
use App\Models\HrPolicy;
use App\Models\HrReportSchedule;
use App\Models\HrSalaryRangeSet;
use App\Models\HrTravelRate;
use App\Models\HrTravelZone;
use App\Models\User;
use App\Settings\SettingsStore;
use App\Team\Departments;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The setup guide: every step from an empty HR Centre to one the whole company uses, in order. A step is done when the
 * HR records show it, or when someone marks it done; it may also be skipped for now. Only those marks are stored (in
 * the settings table); progress is counted fresh each time, so the guide never disagrees with the pages it points to.
 *
 * @phpstan-type Step array{key: string, stage: string, title: string, why: string, admin: bool, how: list<string>, action: string, url: string, files: list<array{label: string, note: string, url: string}>, state: string, by: string|null, count: int|null, of: int|null, unit: string|null, note: string|null, number: int}
 */
final class SetupGuide
{
    public const SETTING = 'hr_setup_guide';

    /** The step a person left the guide to do, so the HR pages can lead them back to it. */
    public const SESSION = 'hr_setup_step';

    public const DONE = 'done';

    public const SKIPPED = 'skipped';

    public const OPEN = 'open';

    public const STAGES = [
        'rules' => 'Set the rules',
        'people' => 'Load your people',
        'extras' => 'Add attendance, pay and growth',
    ];

    public function __construct(
        private readonly SettingsStore $settings,
        private readonly HrAccess $access,
        private readonly DoorStart $door,
    ) {}

    /** Whether this person does this step: administrators do all of them, group HR all but the administrator's; HR for part of the group none. */
    public function canDo(User $user, string $key): bool
    {
        $step = $this->definitions()[$key] ?? null;

        return $step !== null && $this->access->managesGroup($user) && (! ($step['admin'] ?? false) || $user->role === Role::Administrator);
    }

    public function has(string $key): bool
    {
        return isset($this->definitions()[$key]);
    }

    /** The name and place of one step, without counting anything. @return array{title: string, number: int, total: int} */
    public function label(string $key): array
    {
        $keys = array_keys($this->definitions());

        return ['title' => $this->definitions()[$key]['title'], 'number' => (int) array_search($key, $keys, true) + 1, 'total' => count($keys)];
    }

    /** Where the step's work is done. */
    public function url(string $key): string
    {
        return $this->definitions()[$key]['url'];
    }

    /**
     * Every step with its progress, in order.
     *
     * @return Collection<string, Step>
     */
    public function steps(): Collection
    {
        $marks = $this->marks();
        $names = User::query()->whereIn('id', array_column($marks, 'by'))->pluck('name', 'id');
        $progress = $this->progress();
        $number = 0;

        return collect($this->definitions())->map(function (array $step, string $key) use ($marks, $names, $progress, &$number): array {
            $found = $progress[$key] ?? [];
            $mark = $marks[$key] ?? null;

            return [
                'key' => $key,
                'number' => ++$number,
                'admin' => $step['admin'] ?? false,
                'files' => $step['files'] ?? [],
                'state' => ($found['done'] ?? false) ? self::DONE : ($mark['state'] ?? self::OPEN),
                'by' => ($found['done'] ?? false) || $mark === null ? null : ($names[$mark['by']] ?? null),
                'count' => $found['count'] ?? null,
                'of' => $found['of'] ?? null,
                'unit' => $found['unit'] ?? null,
                'note' => $found['note'] ?? null,
            ] + $step;
        });
    }

    /**
     * The step to do next: the first open one this person can do, else the first open one, else none.
     *
     * @param  Collection<string, Step>  $steps
     * @return Step|null
     */
    public function next(Collection $steps, User $user): ?array
    {
        $open = $steps->where('state', self::OPEN);

        return $open->first(fn (array $step): bool => $this->canDo($user, $step['key'])) ?? $open->first();
    }

    /** Marks a step done or skipped, or clears the mark. */
    public function mark(string $key, string $state, User $actor): void
    {
        if (! $this->canDo($actor, $key)) {
            throw new LeaveDenied('An administrator does this step.');
        }

        Cache::lock('hr-setup-guide', 10)->block(5, function () use ($key, $state, $actor): void {
            $marks = $this->marks();
            unset($marks[$key]);

            if ($state !== self::OPEN) {
                $marks[$key] = ['state' => $state, 'by' => $actor->id];
            }

            $this->settings->set(self::SETTING, $marks, $actor);
        });
    }

    /**
     * The staff list ready to fill in: one line for each active person with what their file already holds, in the
     * columns the "Changes" upload reads. The person downloading is not in it: their own file changes go through their manager.
     */
    public function staffList(User $actor): string
    {
        $people = Departments::staff(User::query())->whereKeyNot($actor->id)
            ->with(['employeeProfile.company', 'employeeProfile.grade', 'employeeProfile.costCentre', 'reportsTo'])
            ->orderBy('name')->orderBy('id')->lazy(500);
        $columns = BulkUpload::COLUMNS['changes'];

        return CsvSheet::write($columns, $people->map(function (User $person) use ($columns): array {
            $file = $person->employeeProfile;
            $cells = [
                'email' => $person->email,
                'company' => $file?->company?->name,
                'grade' => $file?->grade?->code,
                'cost_centre' => $file?->costCentre?->code,
                'manager_email' => $person->reportsTo?->is_active ? $person->reportsTo->email : null,
            ];

            foreach (['joined_on', 'probation_ends_on', 'date_of_birth'] as $date) {
                $cells[$date] = $file?->{$date}?->toDateString();
            }

            return array_map(fn (string $column): mixed => array_key_exists($column, $cells) ? $cells[$column] : $file?->{$column}, $columns);
        }));
    }

    /** @return array<string, array{state: string, by: int}> */
    private function marks(): array
    {
        return array_filter(
            (array) $this->settings->get(self::SETTING, []),
            fn (mixed $mark): bool => is_array($mark) && in_array($mark['state'] ?? null, [self::DONE, self::SKIPPED], true) && isset($mark['by']),
        );
    }

    /**
     * What the HR records say about each step. A step with nothing to count is left out and is done only when marked.
     *
     * @return array<string, array{done?: bool, count?: int, of?: int, unit?: string, note?: string}>
     */
    private function progress(): array
    {
        $ids = Departments::staff(User::query())->select('id');
        $total = Departments::staff(User::query())->count();
        $people = fn (int $count, string $unit): array => ['done' => $total > 0 && $count >= $total, 'count' => $count, 'of' => $total, 'unit' => $unit];
        $found = fn (bool $done): array => ['done' => $done];

        $hrHolders = $this->access->hrPeople(withAdministrators: true)
            ->filter(fn (User $user): bool => $user->role !== Role::Administrator)
            ->count();
        $companies = HrCompany::query()->where('is_active', true)->get(['id', 'country', 'status']);
        $confirmed = $companies->where('status', HrCompany::CONFIRMED)->count();
        $files = EmployeeProfile::query()->whereIn('user_id', $ids);
        // The person at the top of the company reports to nobody, so one person without a manager is right.
        $managed = min($total, Departments::staff(User::query())->whereNotNull('reports_to_id')->count() + 1);
        $countries = $companies->pluck('country')->filter()->unique();
        $today = LeaveDesk::today();
        $withHolidays = HrHoliday::query()->where('status', HrHoliday::CONFIRMED)->whereDate('date', '>=', $today)->whereIn('country', $countries)->distinct()->pluck('country');
        $missingHolidays = $countries->diff($withHolidays)->sort()->values();
        $examples = HrTravelRate::query()->where('is_example', true)->count() + HrTravelZone::query()->where('is_example', true)->count();

        return [
            'access' => $found($hrHolders > 0) + ['note' => $hrHolders === 1 ? 'One HR person can use HR Centre. Approvals need a second person, so an administrator covers them until there are two.' : null],
            'companies' => ['done' => $companies->isNotEmpty() && $confirmed === $companies->count(), 'count' => $confirmed, 'of' => $companies->count(), 'unit' => 'companies confirmed'],
            'grades' => $found(HrGrade::query()->exists()),
            'allowances' => $found($this->settings->get(LeaveDesk::SETTING) !== null),
            'holidays' => ['note' => $missingHolidays->isNotEmpty() ? 'No confirmed holidays yet for: '.$missingHolidays->implode(', ').'.' : null],
            'settlement' => $found($this->settings->get(ExitRules::SETTING_RULES) !== null),
            'checklists' => $found($this->settings->get(Checklists::SETTING) !== null),
            'managers' => $people($managed, 'people have the right place in the reporting line'),
            'files' => $people((clone $files)->whereNotNull('joined_on')->whereNotNull('company_id')->count(), 'people have a joining date and a company'),
            'documents' => $people(EmployeeDocument::query()->whereIn('user_id', $ids)->distinct()->count('user_id'), 'people have at least one document'),
            'leave' => $found(HrLeaveImport::query()->whereNull('undone_at')->exists()),
            'pay' => $people(EmployeePay::query()->whereIn('user_id', $ids)->distinct()->count('user_id'), 'people have their pay recorded'),
            'policies' => $found(HrPolicy::query()->whereNull('archived_at')->whereNotNull('current_version_id')->exists()),
            'scanner' => $people((clone $files)->whereNotNull('scanner_user_id')->count(), 'people are linked to the door scanner'),
            'hours' => $found($this->settings->get(AttendanceSettings::SETTING) !== null),
            'bot' => $found(HrAttendanceImport::query()->whereNotNull('machine_token_id')->exists()),
            'door' => $found($this->door->from() !== null),
            'travel' => $found($examples === 0 && HrTravelRate::query()->exists()) + ['note' => $examples > 0 ? $examples.' example '.($examples === 1 ? 'figure is' : 'figures are').' still there.' : null],
            'ranges' => $found(HrSalaryRangeSet::query()->where('status', HrSalaryRangeSet::APPROVED)->exists()),
            'appraisal' => $found(HrAppraisalCycle::query()->where('status', '!=', HrAppraisalCycle::DRAFT)->exists()),
            'courses' => $found(HrCourse::query()->where('status', HrCourse::PUBLISHED)->where('day_one', true)->exists()),
            'payroll' => $found(HrPayrollRun::query()->where('status', '!=', HrPayrollRun::DRAFT)->exists()),
            'report' => $found(HrReportSchedule::query()->exists()),
        ];
    }

    /** @return array<string, array{stage: string, title: string, why: string, how: list<string>, action: string, url: string, admin?: bool, files?: list<array{label: string, note: string, url: string}>}> */
    private function definitions(): array
    {
        $team = route('hr.accounts.index');

        return [
            'access' => [
                'stage' => 'rules', 'admin' => true, 'title' => 'Give HR access',
                'why' => 'HR needs to get in first to set it up.',
                'how' => [
                    'On Staff accounts, add each HR person.',
                    'Give each of them the HR role.',
                ],
                'action' => 'Open Staff accounts', 'url' => $team,
            ],
            'companies' => [
                'stage' => 'rules', 'title' => 'Add your companies and branches',
                'why' => 'The company decides a person\'s currency, working week and public holidays.',
                'how' => [
                    'Add each legal company, then its branches.',
                    'Choose the country, currency and working days.',
                    'Set the status to Confirmed when the details are right.',
                ],
                'action' => 'Add companies', 'url' => route('hr.organisation.index').'#companies',
            ],
            'grades' => [
                'stage' => 'rules', 'title' => 'Add the grades',
                'why' => 'A grade carries the notice period, yearly leave and bonus months.',
                'how' => [
                    'Press "Add the standard grades A to K".',
                    'Correct the notice months and leave days where your policy differs.',
                ],
                'action' => 'Add grades', 'url' => route('hr.organisation.index').'#grades',
            ],
            'allowances' => [
                'stage' => 'rules', 'title' => 'Set the yearly leave',
                'why' => 'Everyone\'s balance starts from these numbers.',
                'how' => [
                    'Enter the annual and sick leave days from your contracts.',
                    'Choose whether annual leave is earned month by month.',
                    'Enter how many unused days may move into the next year.',
                ],
                'action' => 'Set leave days', 'url' => route('hr.leave-rules.index').'#allowances',
            ],
            'holidays' => [
                'stage' => 'rules', 'title' => 'Check the public holidays',
                'why' => 'Holidays are not counted as leave. The UAE list for 2027 is already there.',
                'how' => [
                    'Compare the dates with the official list.',
                    'Islamic holidays show an expected date. Correct and confirm each one when the government announces it.',
                    'Add the holidays of any other country you have staff in.',
                ],
                'action' => 'Check holidays', 'url' => route('hr.leave-rules.index').'#holidays',
            ],
            'settlement' => [
                'stage' => 'rules', 'title' => 'Check the final settlement rules',
                'why' => 'These rules work out gratuity and leave pay when someone leaves. The UAE rule is filled in.',
                'how' => [
                    'Read the UAE rule against your contracts and save it.',
                    'Add a rule for each other country with staff. Without one, no gratuity is calculated there.',
                    'Ask your legal adviser to confirm them.',
                ],
                'action' => 'Check the rules', 'url' => route('hr.exits.index').'#rules',
            ],
            'checklists' => [
                'stage' => 'rules', 'title' => 'Review the joining and leaving checklists',
                'why' => 'Each new joiner and leaver gets a copy, so nothing is forgotten.',
                'how' => [
                    'Read both lists. One line is one task.',
                    'Start a line with "Manager:" or "Employee:" to give it to them. The rest go to HR.',
                    'Save the lists, or mark this step done if they are right as they are.',
                ],
                'action' => 'Review checklists', 'url' => route('hr.leave-rules.index').'#checklists',
            ],
            'managers' => [
                'stage' => 'people', 'title' => 'Check who reports to whom',
                'why' => 'Leave requests go to the reporting manager. Without one, they all land on HR.',
                'how' => [
                    'Open Staff accounts and go through each person.',
                    'Set "Reports to" for everyone except the head of the company.',
                    'Or fill the manager_email column of the staff list in the next step instead.',
                ],
                'action' => 'Open Staff accounts', 'url' => $team,
            ],
            'files' => [
                'stage' => 'people', 'title' => 'Fill the staff files',
                'why' => 'One spreadsheet fills every person\'s file at once.',
                'how' => [
                    'Download the staff list. Everyone is already in it, with what is on file.',
                    'Fill in joining date, company, grade and the rest. Leave a cell empty to keep what is there.',
                    'Save it as CSV UTF-8 and upload it. You see every problem before anything is saved.',
                ],
                'action' => 'Upload the staff list', 'url' => route('hr.reports.upload', ['kind' => 'changes']).'#upload-kind',
                'files' => [['label' => 'Staff list', 'note' => 'Ready to fill in. Delete the lines you have nothing to add to. You are not in it: ask for changes on My file, and your manager approves them.', 'url' => route('hr.setup.staff-list')]],
            ],
            'documents' => [
                'stage' => 'people', 'title' => 'Upload passports, visas and IDs',
                'why' => 'HR is warned 60, 30 and 7 days before each one expires.',
                'how' => [
                    'Name each scan: employee number, kind, expiry date. For example 1024_passport_2029-05-01.pdf.',
                    'Kinds you can use: passport, visa, eid, labour, insurance.',
                    'Upload up to 50 at a time, check the table, then file them.',
                ],
                'action' => 'Upload documents', 'url' => route('hr.document-upload.index').'#upload',
            ],
            'leave' => [
                'stage' => 'people', 'title' => 'Load the leave already taken',
                'why' => 'Until then, everyone shows a full balance.',
                'how' => [
                    'Download the empty file and fill one line for each leave taken since September.',
                    'Upload it. Every line is checked and shown with its days.',
                    'Save it. Nobody gets a notice, and another HR person can undo it.',
                ],
                'action' => 'Upload past leave', 'url' => route('hr.leave-import.index').'#check',
                'files' => [['label' => 'Past leave', 'note' => 'Empty, with the right column names.', 'url' => route('hr.leave-import.template')]],
            ],
            'pay' => [
                'stage' => 'people', 'title' => 'Record pay and bank details',
                'why' => 'Payroll, final settlements and salary letters read from here. Only HR and the person can see it.',
                'how' => [
                    'In the People list, pick a person and choose "Open full file".',
                    'Enter basic, housing, transport and other pay, then the bank details.',
                    'For your own pay, ask for the change on My file. Your manager approves it.',
                ],
                'action' => 'Open the People list', 'url' => route('hr.index').'#people',
            ],
            'policies' => [
                'stage' => 'people', 'title' => 'Upload the company policies',
                'why' => 'Staff read and sign them here, and you see who has not.',
                'how' => [
                    'Add each policy as a PDF.',
                    'Choose who it is for: everyone, or one department, country, company or grade.',
                    'Tick that it needs a signature if it does.',
                ],
                'action' => 'Upload policies', 'url' => route('hr.policies.index').'#library',
            ],
            'scanner' => [
                'stage' => 'extras', 'title' => 'Link people to the door scanner',
                'why' => 'The scanner knows people by its own User ID. Each ID is matched to a person once.',
                'how' => [
                    'Upload one daily report from BioStar 2.',
                    'Match each ID in the unmatched list to a person.',
                    'Mark this step done if some people never use the scanner.',
                ],
                'action' => 'Upload a daily report', 'url' => route('hr.attendance.index').'#imports',
            ],
            'hours' => [
                'stage' => 'extras', 'title' => 'Set the office hours',
                'why' => 'Late arrivals and overtime are worked out from these.',
                'how' => [
                    'Enter the start, the end and the grace minutes.',
                    'Give a company its own hours if they differ.',
                    'Choose who is paid overtime.',
                ],
                'action' => 'Set office hours', 'url' => route('hr.attendance.index').'#settings',
            ],
            'bot' => [
                'stage' => 'extras', 'admin' => true, 'title' => 'Let a bot send the attendance',
                'why' => 'A bot then posts the daily report a few times a day, and HR uploads nothing.',
                'how' => [
                    'On Integrations, under the door scanner, create a token.',
                    'Give it to the bot and ask for the BioStar daily report at about 10:00, 14:00 and 19:00.',
                    'This step completes itself when the first report arrives.',
                ],
                'action' => 'Open Integrations', 'url' => route('hr.integrations.index').'#scanner',
            ],
            'door' => [
                'stage' => 'extras', 'title' => 'Start door attendance',
                'why' => 'Until you start it, nobody is counted as absent or asked to explain a day.',
                'how' => [
                    'Wait until the daily report arrives on its own.',
                    'Tell everyone to use the door when they arrive and leave.',
                    'Choose the first day that counts.',
                ],
                'action' => 'Choose the first day', 'url' => route('hr.attendance.index').'#door-start',
            ],
            'travel' => [
                'stage' => 'extras', 'title' => 'Enter the travel policy',
                'why' => 'The daily allowance, hotel limit and flight class come from this table. It starts with example figures.',
                'how' => [
                    'Replace each example figure with the one in your policy.',
                    'Delete the zones you do not use.',
                ],
                'action' => 'Enter travel figures', 'url' => route('hr.travel.index').'#policy',
            ],
            'ranges' => [
                'stage' => 'extras', 'title' => 'Load the salary ranges',
                'why' => 'Offers and pay reviews are checked against them.',
                'how' => [
                    'Create a range set, then upload the file or type the ranges.',
                    'A second person approves the set before it counts.',
                ],
                'action' => 'Add salary ranges', 'url' => route('hr.rewards.index').'#ranges',
                'files' => [['label' => 'Salary ranges', 'note' => 'Empty, with the right column names.', 'url' => route('hr.rewards.range-sets.template')]],
            ],
            'appraisal' => [
                'stage' => 'extras', 'title' => 'Start the 2027 appraisal',
                'why' => 'Staff can then write their goals and managers approve them.',
                'how' => [
                    'Create the 2027 cycle and check its dates.',
                    'Import the 2026 ratings if you have them.',
                    'Open goal setting.',
                ],
                'action' => 'Create the cycle', 'url' => route('hr.performance.index').'#cycles',
                'files' => [['label' => '2026 ratings', 'note' => 'Empty, with the right column names.', 'url' => route('hr.performance.ratings.template')]],
            ],
            'courses' => [
                'stage' => 'extras', 'title' => 'Publish the first-week courses',
                'why' => 'New joiners are given these automatically, such as anti-harassment.',
                'how' => [
                    'Create a course and tick "First week".',
                    'Add the steps: text, a PDF or a video link. Add a short quiz.',
                    'Publish it.',
                ],
                'action' => 'Create a course', 'url' => route('hr.learning.index').'#builder',
            ],
            'payroll' => [
                'stage' => 'extras', 'title' => 'Prepare the first payroll month',
                'why' => 'Run it beside your current process once, and compare the two.',
                'how' => [
                    'Choose the company and month, and prepare the inputs.',
                    'Compare the figures with what you sent the provider.',
                    'A second person checks it. Then download the file for the provider.',
                ],
                'action' => 'Prepare a month', 'url' => route('hr.payroll.index').'#runs',
            ],
            'report' => [
                'stage' => 'extras', 'title' => 'Schedule the monthly headcount report',
                'why' => 'HR and the CEO then get it in the bell without asking.',
                'how' => [
                    'Choose the headcount report and monthly.',
                    'Pick who receives it.',
                ],
                'action' => 'Schedule a report', 'url' => route('hr.reports.index').'#schedules',
            ],
        ];
    }
}
