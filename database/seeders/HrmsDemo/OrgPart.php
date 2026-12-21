<?php

namespace Database\Seeders\HrmsDemo;

use App\Auth\Role;
use App\Hr\Access\HrScopes;
use App\Models\Department;
use App\Models\EmployeeDependant;
use App\Models\EmployeeDocument;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\HrCostCentre;
use App\Models\HrGrade;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Meridian Group: its companies and branches in six countries, grades A to K, departments, cost centres, and the
 * people, with a reporting line from the chief executive down, an employee file, pay, dependants, identity documents
 * and the HR access grants of the HR team and the country managers.
 */
final class OrgPart
{
    /** The password every demo account signs in with. */
    public const PASSWORD = 'Meridian-demo-2027';

    /**
     * Companies and branches: name, kind, parent code, country, city, currency, working week, employee number prefix,
     * time zone, share of the headcount and the kind of business (which sets the department mix).
     *
     * @var array<string, array{0: string, 1: string, 2: string|null, 3: string, 4: string, 5: string, 6: string, 7: string|null, 8: string, 9: int, 10: string}>
     */
    public const UNITS = [
        'HOLD' => ['Meridian Group Holdings Ltd', 'company', null, 'AE', 'Dubai', 'USD', 'mon_fri', 'MGH', 'Asia/Dubai', 45, 'holding'],
        'MGT' => ['Meridian Gulf Trading LLC', 'company', null, 'AE', 'Dubai', 'AED', 'mon_fri', 'MGT', 'Asia/Dubai', 450, 'trading'],
        'MGT-AUH' => ['Meridian Gulf Trading, Abu Dhabi', 'branch', 'MGT', 'AE', 'Abu Dhabi', 'AED', 'mon_fri', null, 'Asia/Dubai', 90, 'trading'],
        'MGT-SHJ' => ['Meridian Gulf Trading, Sharjah warehouse', 'branch', 'MGT', 'AE', 'Sharjah', 'AED', 'mon_fri', null, 'Asia/Dubai', 60, 'warehouse'],
        'MES' => ['Meridian Engineering Services LLC', 'company', null, 'AE', 'Abu Dhabi', 'AED', 'mon_fri', 'MES', 'Asia/Dubai', 110, 'engineering'],
        'MES-RUW' => ['Meridian Engineering Services, Ruwais site', 'branch', 'MES', 'AE', 'Ruwais', 'AED', 'mon_fri', null, 'Asia/Dubai', 40, 'site'],
        'MFM' => ['Meridian Facilities Management LLC', 'company', null, 'AE', 'Dubai', 'AED', 'mon_fri', 'MFM', 'Asia/Dubai', 160, 'facilities'],
        'MFM-AAN' => ['Meridian Facilities Management, Al Ain', 'branch', 'MFM', 'AE', 'Al Ain', 'AED', 'mon_fri', null, 'Asia/Dubai', 45, 'facilities'],
        'MSA' => ['Meridian Arabia Company', 'company', null, 'SA', 'Riyadh', 'SAR', 'sun_thu', 'MSA', 'Asia/Riyadh', 200, 'trading'],
        'MSA-JED' => ['Meridian Arabia, Jeddah', 'branch', 'MSA', 'SA', 'Jeddah', 'SAR', 'sun_thu', 'MSJ', 'Asia/Riyadh', 85, 'trading'],
        'MSA-DMM' => ['Meridian Arabia, Dammam', 'branch', 'MSA', 'SA', 'Dammam', 'SAR', 'sun_thu', null, 'Asia/Riyadh', 40, 'warehouse'],
        'MRA' => ['Meridian Retail Arabia Company', 'company', null, 'SA', 'Jeddah', 'SAR', 'sun_thu', 'MRA', 'Asia/Riyadh', 70, 'retail'],
        'MRA-KHB' => ['Meridian Retail Arabia, Al Khobar', 'branch', 'MRA', 'SA', 'Al Khobar', 'SAR', 'sun_thu', null, 'Asia/Riyadh', 15, 'retail'],
        'MUK' => ['Meridian UK Ltd', 'company', null, 'GB', 'London', 'GBP', 'mon_fri', 'MUK', 'Europe/London', 140, 'commercial'],
        'MUK-MAN' => ['Meridian UK, Manchester', 'branch', 'MUK', 'GB', 'Manchester', 'GBP', 'mon_fri', null, 'Europe/London', 55, 'commercial'],
        'MUK-BHX' => ['Meridian UK, Birmingham', 'branch', 'MUK', 'GB', 'Birmingham', 'GBP', 'mon_fri', null, 'Europe/London', 25, 'commercial'],
        'MTI' => ['Meridian Technologies India Pvt Ltd', 'company', null, 'IN', 'Bengaluru', 'INR', 'mon_fri', 'MTI', 'Asia/Kolkata', 150, 'tech'],
        'MTI-PNQ' => ['Meridian Technologies India, Pune', 'branch', 'MTI', 'IN', 'Pune', 'INR', 'mon_fri', null, 'Asia/Kolkata', 70, 'tech'],
        'MTI-MAA' => ['Meridian Technologies India, Chennai', 'branch', 'MTI', 'IN', 'Chennai', 'INR', 'mon_fri', null, 'Asia/Kolkata', 35, 'tech'],
        'MDL' => ['Meridian Digital Labs Pvt Ltd', 'company', null, 'IN', 'Hyderabad', 'INR', 'mon_fri', 'MDL', 'Asia/Kolkata', 60, 'tech'],
        'MDL-BOM' => ['Meridian Digital Labs, Mumbai', 'branch', 'MDL', 'IN', 'Mumbai', 'INR', 'mon_fri', null, 'Asia/Kolkata', 20, 'tech'],
        'MAP' => ['Meridian Asia Pacific Pte Ltd', 'company', null, 'SG', 'Singapore', 'SGD', 'mon_fri', 'MAP', 'Asia/Singapore', 100, 'commercial'],
        'MDE' => ['Meridian Deutschland GmbH', 'company', null, 'DE', 'Frankfurt', 'EUR', 'mon_fri', 'MDE', 'Europe/Berlin', 90, 'commercial'],
        'MDE-HAM' => ['Meridian Deutschland, Hamburg', 'branch', 'MDE', 'DE', 'Hamburg', 'EUR', 'mon_fri', null, 'Europe/Berlin', 30, 'commercial'],
        'MDE-MUC' => ['Meridian Deutschland, Munich', 'branch', 'MDE', 'DE', 'Munich', 'EUR', 'mon_fri', null, 'Europe/Berlin', 20, 'commercial'],
    ];

    /** @var array<string, array<string, int>> The department mix of each kind of business, in percent. */
    private const MIX = [
        'holding' => ['Finance' => 28, 'Human Resources' => 16, 'IT' => 16, 'Legal' => 12, 'Marketing' => 10, 'Procurement' => 8, 'Operations' => 10],
        'trading' => ['Sales' => 28, 'Customer Service' => 15, 'Operations' => 26, 'Finance' => 8, 'Human Resources' => 5, 'IT' => 5, 'Procurement' => 8, 'Marketing' => 5],
        'warehouse' => ['Operations' => 82, 'Customer Service' => 6, 'Finance' => 4, 'Human Resources' => 4, 'Procurement' => 4],
        'engineering' => ['Engineering' => 50, 'Operations' => 18, 'Procurement' => 8, 'Finance' => 7, 'Human Resources' => 5, 'IT' => 5, 'Sales' => 7],
        'site' => ['Engineering' => 30, 'Operations' => 62, 'Human Resources' => 4, 'Procurement' => 4],
        'facilities' => ['Operations' => 76, 'Customer Service' => 8, 'Finance' => 5, 'Human Resources' => 5, 'Procurement' => 3, 'Sales' => 3],
        'retail' => ['Sales' => 55, 'Customer Service' => 15, 'Operations' => 15, 'Finance' => 6, 'Human Resources' => 5, 'Marketing' => 4],
        'commercial' => ['Sales' => 24, 'Customer Service' => 14, 'Engineering' => 22, 'Operations' => 14, 'Finance' => 8, 'Human Resources' => 5, 'IT' => 5, 'Marketing' => 5, 'Legal' => 3],
        'tech' => ['Engineering' => 56, 'IT' => 9, 'Customer Service' => 12, 'Sales' => 6, 'Finance' => 5, 'Human Resources' => 5, 'Marketing' => 4, 'Operations' => 3],
    ];

    /** Kinds of business whose operations teams are shop-floor labour led by supervisors with larger teams. */
    private const LABOUR = ['warehouse', 'site', 'facilities'];

    public const DEPARTMENTS = ['Operations', 'Sales', 'Customer Service', 'Engineering', 'Finance', 'Human Resources', 'IT', 'Legal', 'Marketing', 'Procurement'];

    private const DEPT_CODES = ['Operations' => 'OPS', 'Sales' => 'SAL', 'Customer Service' => 'CSV', 'Engineering' => 'ENG', 'Finance' => 'FIN', 'Human Resources' => 'HRM', 'IT' => 'ITS', 'Legal' => 'LEG', 'Marketing' => 'MKT', 'Procurement' => 'PRC'];

    /** @var array<string, array{staff: list<string>, senior: list<string>, manager: string, head: string, labour?: list<string>, supervisor?: string}> */
    private const TITLES = [
        'Operations' => ['staff' => ['Operations Coordinator', 'Operations Executive', 'Planner', 'Inventory Controller', 'Quality Inspector'], 'senior' => ['Senior Operations Executive', 'Operations Analyst'], 'manager' => 'Operations Manager', 'head' => 'Head of Operations', 'labour' => ['Warehouse Operative', 'Forklift Driver', 'Storekeeper', 'Driver', 'Technician', 'Cleaner', 'Security Guard', 'Electrician', 'Plumber', 'HVAC Technician', 'Helper'], 'supervisor' => 'Shift Supervisor'],
        'Sales' => ['staff' => ['Sales Executive', 'Account Executive', 'Business Development Executive', 'Sales Coordinator', 'Inside Sales Representative'], 'senior' => ['Senior Account Executive', 'Key Account Manager'], 'manager' => 'Sales Manager', 'head' => 'Head of Sales'],
        'Customer Service' => ['staff' => ['Customer Service Executive', 'Customer Support Agent', 'Service Desk Agent'], 'senior' => ['Senior Customer Service Executive', 'Customer Success Specialist'], 'manager' => 'Customer Service Team Leader', 'head' => 'Head of Customer Service'],
        'Engineering' => ['staff' => ['Software Engineer', 'QA Engineer', 'Site Engineer', 'Project Engineer', 'Design Engineer', 'Data Analyst'], 'senior' => ['Senior Software Engineer', 'Senior Project Engineer', 'Solutions Architect', 'Lead Engineer'], 'manager' => 'Engineering Manager', 'head' => 'Head of Engineering'],
        'Finance' => ['staff' => ['Accountant', 'Accounts Payable Officer', 'Accounts Receivable Officer', 'Payroll Officer', 'Finance Assistant'], 'senior' => ['Senior Accountant', 'Financial Analyst'], 'manager' => 'Finance Manager', 'head' => 'Head of Finance'],
        'Human Resources' => ['staff' => ['HR Officer', 'HR Assistant', 'Recruiter', 'Payroll and Benefits Officer'], 'senior' => ['HR Business Partner', 'Talent Acquisition Specialist'], 'manager' => 'HR Manager', 'head' => 'HR Manager'],
        'IT' => ['staff' => ['IT Support Engineer', 'Systems Administrator', 'Network Engineer', 'Service Desk Analyst'], 'senior' => ['Senior Systems Engineer', 'IT Security Analyst'], 'manager' => 'IT Manager', 'head' => 'Head of IT'],
        'Legal' => ['staff' => ['Legal Counsel', 'Paralegal', 'Compliance Officer'], 'senior' => ['Senior Legal Counsel', 'Compliance Manager'], 'manager' => 'Legal Manager', 'head' => 'Head of Legal'],
        'Marketing' => ['staff' => ['Marketing Executive', 'Digital Marketing Specialist', 'Content Writer', 'Graphic Designer'], 'senior' => ['Brand Manager', 'Senior Marketing Executive'], 'manager' => 'Marketing Manager', 'head' => 'Head of Marketing'],
        'Procurement' => ['staff' => ['Buyer', 'Procurement Officer', 'Purchasing Assistant'], 'senior' => ['Senior Buyer', 'Category Specialist'], 'manager' => 'Procurement Manager', 'head' => 'Head of Procurement'],
    ];

    /** Monthly gross pay in US dollars by grade, before the country's level of pay. */
    private const GRADE_PAY = ['A' => 650, 'B' => 950, 'C' => 1600, 'D' => 2400, 'E' => 3300, 'F' => 4600, 'G' => 6200, 'H' => 8200, 'I' => 11000, 'J' => 15500, 'K' => 26000];

    /** @var array<string, array{0: float, 1: float}> A country's level of pay against the Gulf, and dollars to its currency. */
    private const COUNTRY_PAY = ['AE' => [1.0, 3.6725], 'SA' => [1.0, 3.75], 'GB' => [1.3, 0.79], 'IN' => [0.3, 83.0], 'SG' => [1.1, 1.35], 'DE' => [1.2, 0.92]];

    /** @var array<string, array{name: string, email: string, gender: string, nationality: string, role: Role}> */
    private const PERSONAS = [
        'admin' => ['name' => 'Alex Morgan', 'email' => 'admin@meridian.example', 'gender' => 'male', 'nationality' => 'British', 'role' => Role::Administrator],
        'chief' => ['name' => 'Priya Nair', 'email' => 'chief.hr@meridian.example', 'gender' => 'female', 'nationality' => 'Indian', 'role' => Role::HumanResources],
        'country' => ['name' => 'Layla Haddad', 'email' => 'hr.uae@meridian.example', 'gender' => 'female', 'nationality' => 'Lebanese', 'role' => Role::HumanResources],
        'company' => ['name' => 'Faisal Al-Otaibi', 'email' => 'hr.riyadh@meridian.example', 'gender' => 'male', 'nationality' => 'Saudi', 'role' => Role::HumanResources],
        'viewer' => ['name' => 'James Whitfield', 'email' => 'gm.uk@meridian.example', 'gender' => 'male', 'nationality' => 'British', 'role' => Role::Manager],
        'manager' => ['name' => 'Sara Lindqvist', 'email' => 'manager@meridian.example', 'gender' => 'female', 'nationality' => 'Swedish', 'role' => Role::Manager],
        'employee' => ['name' => 'Daniel Okafor', 'email' => 'employee@meridian.example', 'gender' => 'male', 'nationality' => 'Nigerian', 'role' => Role::Employee],
    ];

    /** @var list<array<string, mixed>> People planned, in the order they are written. */
    private array $plan = [];

    /** @var array<string, true> Email addresses taken. */
    private array $emails = [];

    public function __construct(private readonly Demo $demo) {}

    public function run(): void
    {
        $this->companies();
        $this->grades();
        $this->departments();
        $this->costCentres();
        $this->planPeople();
        $this->writePeople();
        $this->files();
        $this->pay();
        $this->dependants();
        $this->documents();
        $this->grants();

        app(HrScopes::class)->forget();
    }

    private function companies(): void
    {
        foreach (self::UNITS as $code => [$name, $kind, $parent, $country, $city, $currency, $pattern, $prefix, $zone, $weight, $business]) {
            $parentId = $parent === null ? null : $this->demo->codes[$parent];
            $id = $this->demo->insertGetId('hr_companies', $this->demo->row(HrCompany::class, [
                'name' => $name, 'kind' => $kind, 'parent_id' => $parentId, 'country' => $country, 'city' => $city,
                'timezone' => $zone, 'currency' => $currency, 'work_pattern' => $pattern, 'leave_counting' => 'working',
                'employee_no_prefix' => $prefix, 'employee_no_next' => 1, 'status' => HrCompany::CONFIRMED, 'is_active' => true,
            ]));
            $this->demo->codes[$code] = $id;
            $this->demo->companies[$id] = [
                'id' => $id, 'code' => $code, 'name' => $name, 'kind' => $kind, 'parent' => $parentId, 'country' => $country,
                'city' => $city, 'currency' => $currency, 'pattern' => $pattern, 'prefix' => $prefix, 'zone' => $zone,
                'weight' => $weight, 'business' => $business,
            ];
        }
    }

    private function grades(): void
    {
        $grades = [
            'A' => ['Grade A', 'Entry', 'Operative', 1, 22.0, 0.5],
            'B' => ['Grade B', 'Entry', 'Skilled operative', 1, 22.0, 0.5],
            'C' => ['Grade C', 'Professional', 'Associate', 1, 25.0, 1.0],
            'D' => ['Grade D', 'Professional', 'Professional', 1, 25.0, 1.0],
            'E' => ['Grade E', 'Professional', 'Senior professional', 1, 25.0, 1.0],
            'F' => ['Grade F', 'Management', 'Manager', 2, 25.0, 1.5],
            'G' => ['Grade G', 'Management', 'Senior manager', 2, 25.0, 1.5],
            'H' => ['Grade H', 'Leadership', 'Head of department', 3, 25.0, 2.0],
            'I' => ['Grade I', 'Leadership', 'General manager', 3, 25.0, 2.0],
            'J' => ['Grade J', 'Executive', 'Executive', 3, 30.0, 2.5],
            'K' => ['Grade K', 'Executive', 'Chief executive', 3, 30.0, 3.0],
        ];
        $order = 0;
        $class = 10;

        foreach ($grades as $code => [$name, $band, $level, $notice, $leave, $bonus]) {
            $this->demo->grades[$code] = $this->demo->insertGetId('hr_grades', $this->demo->row(HrGrade::class, [
                'code' => $code, 'name' => $name, 'band' => $band, 'career_level' => $level, 'position_class_from' => $class,
                'position_class_to' => $class + 1, 'notice_months' => $notice, 'annual_leave_days' => $leave,
                'bonus_months' => $bonus, 'sort_order' => ++$order, 'is_active' => true,
            ]));
            $class += 2;
        }
    }

    private function departments(): void
    {
        foreach (self::DEPARTMENTS as $order => $name) {
            $this->demo->departments[$name] = $this->demo->insertGetId('departments', $this->demo->row(Department::class, [
                'name' => $name, 'sort_order' => ($order + 1) * 10,
            ]));
        }
    }

    /** One cost centre per department each company has; a branch books to its company's. */
    private function costCentres(): void
    {
        foreach ($this->demo->companies as $id => $company) {
            if ($company['kind'] !== 'company') {
                continue;
            }

            $departments = [];

            foreach ($this->demo->withBranches($id) as $unit) {
                $departments += self::MIX[$this->demo->companies[$unit]['business']];
            }

            foreach (array_keys($departments) as $index => $department) {
                $this->demo->costCentres[$id][$department] = $this->demo->insertGetId('hr_cost_centres', $this->demo->row(HrCostCentre::class, [
                    'company_id' => $id, 'code' => $company['code'].'-'.self::DEPT_CODES[$department], 'name' => $department,
                    'gl_code' => (6100 + $index * 10).'-'.self::DEPT_CODES[$department], 'is_active' => true,
                ]));
            }
        }
    }

    /** Works out everyone in the group: who they are, where they sit and whom they report to. Nothing is written yet. */
    private function planPeople(): void
    {
        $demo = $this->demo;
        $counts = $this->headcounts();
        $id = fn (string $code): int => $demo->codes[$code];

        $ceo = $this->person($id('HOLD'), 'Operations', 'K', 'ceo', 'Group Chief Executive Officer', null, ['nationality' => 'British', 'years' => 11]);
        $execs = [
            'Finance' => $this->person($id('HOLD'), 'Finance', 'J', 'exec', 'Group Chief Financial Officer', $ceo, ['years' => 9]),
            'Human Resources' => $this->persona('chief', $id('HOLD'), 'Human Resources', 'J', 'Group HR Director', $ceo, 8),
            'IT' => $this->person($id('HOLD'), 'IT', 'J', 'exec', 'Group Chief Information Officer', $ceo, ['years' => 6]),
            'Legal' => $this->person($id('HOLD'), 'Legal', 'J', 'exec', 'Group General Counsel', $ceo, ['years' => 7]),
            'Operations' => $this->person($id('HOLD'), 'Operations', 'J', 'exec', 'Group Chief Operating Officer', $ceo, ['years' => 10]),
        ];
        $execs['Marketing'] = $this->person($id('HOLD'), 'Marketing', 'I', 'exec', 'Group Marketing Director', $execs['Operations'], ['years' => 5]);
        $execs['Procurement'] = $this->person($id('HOLD'), 'Procurement', 'I', 'exec', 'Group Procurement Director', $execs['Operations'], ['years' => 6]);

        $heads = [];
        $countryHeads = [
            'AE' => ['MGT', 'Country Manager, UAE'],
            'SA' => ['MSA', 'Country Manager, Saudi Arabia'],
            'GB' => ['MUK', 'Country Manager, UK'],
            'IN' => ['MTI', 'Country Manager, India'],
            'SG' => ['MAP', 'Country Manager, Singapore'],
            'DE' => ['MDE', 'Country Manager, Germany'],
        ];

        foreach ($countryHeads as $country => [$code, $title]) {
            $heads[$id($code)] = $country === 'GB'
                ? $this->persona('viewer', $id($code), 'Operations', 'J', $title, $ceo, 9)
                : $this->person($id($code), 'Operations', 'J', 'country', $title, $ceo, ['years' => 6 + $demo->rand(0, 5)]);
        }

        foreach ($demo->companies as $unitId => $company) {
            if (isset($heads[$unitId]) || $company['code'] === 'HOLD') {
                continue;
            }

            if ($company['kind'] === 'company') {
                $head = $heads[$id($countryHeads[$company['country']][0])];
                $heads[$unitId] = $this->person($unitId, 'Operations', 'I', 'gm', 'General Manager', $head, ['years' => 4 + $demo->rand(0, 5)]);
            }
        }

        foreach ($demo->companies as $unitId => $company) {
            if ($company['kind'] === 'branch') {
                $heads[$unitId] = $this->person($unitId, 'Operations', 'H', 'gm', 'Branch Manager, '.$company['city'], $heads[$company['parent']], ['years' => 3 + $demo->rand(0, 5)]);
            }
        }

        foreach ($demo->companies as $unitId => $company) {
            $taken = $company['code'] === 'HOLD' ? 1 + count($execs) : 1;
            $members = $this->departmentSizes($company, max(0, $counts[$unitId] - $taken));
            $labour = in_array($company['business'], self::LABOUR, true);

            foreach ($members as $department => $size) {
                if ($size <= 0) {
                    continue;
                }

                $team = [];
                $head = $company['code'] === 'HOLD' ? $execs[$department] : null;

                if ($head === null) {
                    $head = match (true) {
                        $company['code'] === 'MGT' && $department === 'Human Resources' => $this->persona('country', $unitId, $department, 'G', 'HR Manager, UAE', $heads[$unitId], 6),
                        $company['code'] === 'MSA' && $department === 'Human Resources' => $this->persona('company', $unitId, $department, 'F', 'HR Officer, Riyadh', $heads[$unitId], 4),
                        default => $this->person($unitId, $department, $size >= 25 ? 'H' : ($size >= 6 ? 'G' : 'F'), 'head', $company['kind'] === 'branch' && $size < 6 ? self::TITLES[$department]['manager'] : self::TITLES[$department]['head'], $heads[$unitId], []),
                    };
                    $size--;
                }

                if ($company['code'] === 'HOLD' && $department === 'IT') {
                    $this->persona('admin', $unitId, 'IT', 'G', 'HR Systems Administrator', $head, 5);
                    $size--;
                }

                if ($company['code'] === 'MGT' && $department === 'Sales') {
                    $sara = $this->persona('manager', $unitId, 'Sales', 'F', 'Sales Manager', $head, 4);
                    $this->persona('employee', $unitId, 'Sales', 'C', 'Account Executive', $sara, 2);

                    for ($i = 0; $i < 7; $i++) {
                        $this->person($unitId, 'Sales', $demo->pick(['C', 'C', 'D', 'D', 'E']), 'staff', $demo->pick(self::TITLES['Sales']['staff']), $sara, []);
                    }

                    $size -= 9;
                }

                for ($i = 0; $i < $size; $i++) {
                    $team[] = $this->person($unitId, $department, 'C', 'staff', '', null, ['labour' => $labour && $department === 'Operations']);
                }

                $this->arrange($head, $team, $labour && $department === 'Operations' ? 16 : 8, $department, $labour && $department === 'Operations');
            }
        }

        $this->leavers();
    }

    /**
     * Each company's and branch's share of the active headcount, at least three each.
     *
     * @return array<int, int>
     */
    private function headcounts(): array
    {
        $total = array_sum(array_column($this->demo->companies, 'weight'));
        $counts = [];
        $minimums = [];

        foreach ($this->demo->companies as $id => $company) {
            $minimums[$id] = match ($company['code']) {
                'HOLD' => 12,
                'MGT' => 24,
                'MSA', 'MSA-JED', 'MTI', 'MDE' => 5,
                default => 3,
            };
            $counts[$id] = max($minimums[$id], (int) round($company['weight'] * $this->demo->staff / $total));
        }

        $byWeight = array_keys($this->demo->companies);
        usort($byWeight, fn (int $a, int $b): int => $this->demo->companies[$b]['weight'] <=> $this->demo->companies[$a]['weight']);
        $difference = $this->demo->staff - array_sum($counts);

        while ($difference !== 0) {
            $moved = false;

            foreach ($byWeight as $id) {
                if ($difference === 0) {
                    break;
                }

                if ($difference > 0) {
                    $counts[$id]++;
                    $difference--;
                    $moved = true;
                } elseif ($counts[$id] > $minimums[$id]) {
                    $counts[$id]--;
                    $difference++;
                    $moved = true;
                }
            }

            if (! $moved) {
                break;
            }
        }

        return $counts;
    }

    /**
     * How many people each department of a company or branch has, by its kind of business. Departments a persona
     * sits in are never left empty.
     *
     * @param  array<string, mixed>  $company
     * @return array<string, int>
     */
    private function departmentSizes(array $company, int $people): array
    {
        $mix = self::MIX[$company['business']];
        $sizes = [];

        foreach ($mix as $department => $percent) {
            $sizes[$department] = (int) floor($people * $percent / 100);
        }

        $left = $people - array_sum($sizes);
        $order = array_keys($mix);
        arsort($mix);

        foreach (array_keys($mix) as $department) {
            if ($left <= 0) {
                break;
            }

            $sizes[$department]++;
            $left--;
        }

        $needs = match ($company['code']) {
            'HOLD' => ['IT' => 1],
            'MGT' => ['Sales' => 12, 'Human Resources' => 2],
            'MSA', 'MSA-JED', 'MTI', 'MDE' => ['Human Resources' => 1],
            default => [],
        };

        foreach ($needs as $department => $minimum) {
            while (($sizes[$department] ?? 0) < $minimum) {
                $donor = array_key_first(array_filter($sizes, fn (int $size, string $name): bool => ! isset($needs[$name]) && $size > 1, ARRAY_FILTER_USE_BOTH));

                if ($donor === null) {
                    break;
                }

                $sizes[$donor]--;
                $sizes[$department] = ($sizes[$department] ?? 0) + 1;
            }
        }

        return array_intersect_key(array_replace(array_fill_keys($order, 0), $sizes), $sizes);
    }

    /**
     * Places a department's people under its head: a team of up to $span reports each, with team leads drawn from the
     * team when it is larger, and their grades and titles by where they end up.
     *
     * @param  list<int>  $team  Indexes into the plan.
     */
    private function arrange(int $head, array $team, int $span, string $department, bool $labour, int $depth = 1): void
    {
        if (count($team) <= $span + 2) {
            foreach ($team as $member) {
                $this->plan[$member]['manager'] = $head;
                $this->title($member, $department, $labour, false, $depth);
            }

            return;
        }

        $leads = min($span, (int) ceil(count($team) / ($span + 1)));
        $managers = array_slice($team, 0, $leads);
        $rest = array_slice($team, $leads);
        $chunks = array_chunk($rest, (int) ceil(count($rest) / $leads));

        foreach ($managers as $index => $manager) {
            $this->plan[$manager]['manager'] = $head;
            $this->title($manager, $department, $labour, true, $depth);
            $this->arrange($manager, $chunks[$index] ?? [], $labour && $depth >= 1 ? 18 : $span, $department, $labour, $depth + 1);
        }
    }

    private function title(int $member, string $department, bool $labour, bool $leads, int $depth): void
    {
        $demo = $this->demo;
        $titles = self::TITLES[$department];

        if ($leads) {
            $this->plan[$member]['level'] = 'manager';
            $this->plan[$member]['grade'] = $labour ? ($depth >= 2 ? 'C' : 'D') : ($depth >= 2 ? 'E' : 'F');
            $this->plan[$member]['designation'] = $labour ? $titles['supervisor'] : ($depth >= 2 ? 'Team Leader, '.$department : $titles['manager']);
            $this->plan[$member]['type'] = 'employee';

            return;
        }

        $this->plan[$member]['level'] = 'staff';

        if ($labour) {
            $this->plan[$member]['grade'] = $demo->pick(['A', 'A', 'A', 'B', 'B']);
            $this->plan[$member]['designation'] = $demo->pick($titles['labour']);
            $this->plan[$member]['type'] = 'labour';

            return;
        }

        $senior = $demo->chance(0.25);
        $this->plan[$member]['grade'] = $senior ? 'E' : $demo->pick(['B', 'C', 'C', 'D', 'D']);
        $this->plan[$member]['designation'] = $demo->pick($senior ? $titles['senior'] : $titles['staff']);
        $this->plan[$member]['type'] = in_array($department, ['Engineering', 'IT'], true) && $demo->chance(0.06) ? 'consultant' : 'employee';
    }

    /**
     * People who left in the last twelve months: their accounts are disabled and their files carry the last day.
     * Two of them were managers whose teams have not been given a new manager yet, so HR decides that team's leave.
     */
    private function leavers(): void
    {
        $demo = $this->demo;
        $count = $demo->scaled(90, 4);
        $staff = array_keys(array_filter($this->plan, fn (array $person): bool => $person['level'] === 'staff' && $person['persona'] === null));

        for ($i = 0; $i < $count; $i++) {
            $like = $this->plan[$demo->pick($staff)];
            $index = $this->person($like['unit'], $like['dept'], $like['grade'], 'staff', $like['designation'], $like['manager'], ['labour' => $like['type'] === 'labour']);
            $this->plan[$index]['type'] = $like['type'];
            $this->plan[$index]['left'] = $demo->today->subDays($demo->rand(7, 360));
            $this->plan[$index]['active'] = false;
        }

        foreach (['MGT' => 3, 'MSA' => 2] as $code => $orphans) {
            $unit = $demo->codes[$code];
            $team = array_values(array_filter($staff, fn (int $index): bool => $this->plan[$index]['unit'] === $unit && $this->plan[$index]['dept'] === 'Operations'));

            if (count($team) < $orphans) {
                continue;
            }

            $former = $this->person($unit, 'Operations', 'F', 'manager', 'Operations Manager', $this->plan[$team[0]]['manager'], ['years' => 5]);
            $this->plan[$former]['left'] = $demo->today->subDays($demo->rand(12, 25));
            $this->plan[$former]['active'] = false;

            foreach (array_slice($team, 1, $orphans) as $member) {
                $this->plan[$member]['manager'] = $former;
            }
        }
    }

    /**
     * Plans one person and returns their place in the plan.
     *
     * @param  array{nationality?: string, years?: int, labour?: bool}  $options
     */
    private function person(int $unit, string $department, string $grade, string $level, string $designation, ?int $manager, array $options): int
    {
        $demo = $this->demo;
        $company = $demo->companies[$unit];
        $labour = $options['labour'] ?? false;
        $nationality = $options['nationality'] ?? (string) $demo->weighted($labour && in_array($company['country'], ['AE', 'SA'], true) ? Names::LABOUR_MIX : Names::MIX[$company['country']]);
        $gender = $labour ? ($demo->chance(0.04) ? 'female' : 'male') : ($demo->chance(in_array($department, ['Human Resources', 'Marketing', 'Customer Service'], true) ? 0.62 : 0.38) ? 'female' : 'male');
        ['first' => $first, 'last' => $last] = Names::draw($demo, $nationality, $gender);

        return $this->add([
            'first' => $first, 'last' => $last, 'name' => $first.' '.$last, 'gender' => $gender, 'nationality' => $nationality,
            'unit' => $unit, 'dept' => $department, 'grade' => $grade, 'level' => $level, 'designation' => $designation,
            'manager' => $manager, 'years' => $options['years'] ?? null, 'persona' => null, 'email' => null,
            'role' => null, 'type' => $labour ? 'labour' : 'employee',
        ]);
    }

    private function persona(string $key, int $unit, string $department, string $grade, string $designation, ?int $manager, int $years): int
    {
        $persona = self::PERSONAS[$key];
        [$first, $last] = explode(' ', $persona['name'], 2);

        return $this->add([
            'first' => $first, 'last' => $last, 'name' => $persona['name'], 'gender' => $persona['gender'],
            'nationality' => $persona['nationality'], 'unit' => $unit, 'dept' => $department, 'grade' => $grade,
            'level' => match ($key) {
                'chief' => 'exec',
                'viewer' => 'country',
                'manager' => 'manager',
                'employee', 'admin' => 'staff',
                default => 'head',
            },
            'designation' => $designation, 'manager' => $manager, 'years' => $years, 'persona' => $key,
            'email' => $persona['email'], 'role' => $persona['role'], 'type' => 'employee',
        ]);
    }

    /** @param  array<string, mixed>  $person */
    private function add(array $person): int
    {
        $this->plan[] = $person + ['active' => true, 'left' => null];

        return array_key_last($this->plan);
    }

    /** Writes the accounts, then fills in whom each reports to and their department, now that everyone has an id. */
    private function writePeople(): void
    {
        $demo = $this->demo;
        $password = Hash::make(self::PASSWORD);
        $secret = $demo->row(User::class, ['two_factor_secret' => UserFactory::TWO_FACTOR_SECRET], false)['two_factor_secret'];
        $reports = [];

        foreach ($this->plan as $index => $person) {
            if ($person['manager'] !== null) {
                $reports[$person['manager']] = ($reports[$person['manager']] ?? 0) + 1;
            }
        }

        $rows = [];

        foreach ($this->plan as $index => &$person) {
            $person['joined'] = $this->joinedOn($person);
            $person['work_email'] = $this->workEmail($person);
            $person['email'] ??= $person['work_email'];
            $person['role'] ??= isset($reports[$index]) ? Role::Manager : Role::Employee;
            $created = $person['joined']->setTime(9, 0)->format('Y-m-d H:i:s');
            $rows[] = [
                'name' => $person['name'],
                'email' => $person['email'],
                'email_verified_at' => $created,
                'password' => $password,
                'role' => $person['role']->value,
                'is_active' => $person['active'],
                'two_factor_secret' => $secret,
                'two_factor_confirmed_at' => $created,
                'password_changed_at' => $created,
                'last_login_at' => $person['active'] && $demo->chance(0.7) ? $demo->at($demo->today->subDays($demo->rand(0, 20))) : null,
                'created_at' => $created,
                'updated_at' => $person['left']?->setTime(18, 0)->format('Y-m-d H:i:s') ?? $created,
            ];
        }
        unset($person);

        $demo->insert('users', $rows);
        $ids = DB::table('users')->pluck('id', 'email')->all();

        foreach ($this->plan as $index => $person) {
            $this->plan[$index]['id'] = (int) $ids[$person['email']];
        }

        foreach ($this->plan as $person) {
            $managerId = $person['manager'] === null ? null : $this->plan[$person['manager']]['id'];
            DB::table('users')->where('id', $person['id'])->update([
                'reports_to_id' => $managerId,
                'department_id' => $demo->departments[$person['dept']],
            ]);
            $company = $demo->companies[$person['unit']];
            $demo->people[$person['id']] = [
                'id' => $person['id'], 'name' => $person['name'], 'first' => $person['first'], 'last' => $person['last'],
                'email' => $person['email'], 'work_email' => $person['work_email'], 'gender' => $person['gender'],
                'nationality' => $person['nationality'], 'unit' => $person['unit'],
                'company' => $company['parent'] ?? $person['unit'], 'country' => $company['country'], 'dept' => $person['dept'],
                'grade' => $person['grade'], 'level' => $person['level'], 'designation' => $person['designation'],
                'type' => $person['type'], 'joined' => $person['joined'], 'left' => $person['left'], 'active' => $person['active'],
                'manager' => $managerId, 'role' => $person['role'], 'persona' => $person['persona'],
                'dob' => $this->birthday($person),
            ];

            if ($person['persona'] !== null) {
                $demo->personas[$person['persona']] = $person['id'];
            }
        }

        $heads = [
            'Finance' => 'Group Chief Financial Officer', 'Human Resources' => 'Group HR Director', 'IT' => 'Group Chief Information Officer',
            'Legal' => 'Group General Counsel', 'Operations' => 'Group Chief Operating Officer', 'Marketing' => 'Group Marketing Director',
            'Procurement' => 'Group Procurement Director',
        ];

        foreach (self::DEPARTMENTS as $department) {
            $head = isset($heads[$department])
                ? $this->find(fn (array $person): bool => $person['designation'] === $heads[$department])
                : $this->find(fn (array $person): bool => $person['dept'] === $department && $person['level'] === 'head' && $person['active'] && in_array($demo->companies[$person['unit']]['code'], ['MGT', 'MTI', 'MUK'], true));

            if ($head !== null) {
                DB::table('departments')->where('id', $demo->departments[$department])->update(['head_user_id' => $head]);
            }
        }
    }

    /** @param  callable(array<string, mixed>): bool  $test */
    private function find(callable $test): ?int
    {
        foreach ($this->demo->people as $person) {
            if ($test($person)) {
                return $person['id'];
            }
        }

        return null;
    }

    /**
     * When a person joined: leaders long ago, most staff within the last few years, a few in the last months. A leaver
     * joined at least four months before their last day.
     *
     * @param  array<string, mixed>  $person
     */
    private function joinedOn(array $person): CarbonImmutable
    {
        $demo = $this->demo;
        $today = $demo->today;

        if ($person['years'] !== null) {
            return $today->subYears($person['years'])->subDays($demo->rand(0, 300));
        }

        $roll = $demo->rand(1, 100);
        $days = match (true) {
            $roll <= 6 => $demo->rand(5, 180),
            $roll <= 14 => $demo->rand(181, 365),
            $roll <= 45 => $demo->rand(366, 3 * 365),
            $roll <= 80 => $demo->rand(3 * 365, 6 * 365),
            default => $demo->rand(6 * 365, 12 * 365),
        };
        $joined = $today->subDays($days);

        if ($person['left'] !== null && $joined->greaterThan($person['left']->subMonths(4))) {
            $joined = $person['left']->subDays($demo->rand(130, 1800));
        }

        return $joined;
    }

    /** @param  array<string, mixed>  $person */
    private function workEmail(array $person): string
    {
        $base = Names::slug($person['first']).'.'.Names::slug($person['last']);
        $email = $base.'@meridian.example';
        $n = 2;

        while (isset($this->emails[$email]) || isset(array_flip(array_column(self::PERSONAS, 'email'))[$email])) {
            $email = $base.$n.'@meridian.example';
            $n++;
        }

        $this->emails[$email] = true;

        return $email;
    }

    /** @param  array<string, mixed>  $person */
    private function birthday(array $person): CarbonImmutable
    {
        $demo = $this->demo;
        $age = match ($person['level']) {
            'ceo' => $demo->rand(52, 59),
            'exec', 'country' => $demo->rand(44, 56),
            'gm', 'head' => $demo->rand(36, 52),
            'manager' => $demo->rand(30, 46),
            default => $demo->rand(22, 45) + ($demo->chance(0.1) ? $demo->rand(5, 15) : 0),
        };

        return $demo->today->subYears($age)->subDays($demo->rand(0, 364));
    }

    /** The employee file: company, grade, cost centre, title, joining, probation, personal and bank details. */
    private function files(): void
    {
        $demo = $this->demo;
        $numbers = [];
        $hrPartners = $this->hrPartners();
        $people = $demo->people;
        uasort($people, fn (array $a, array $b): int => [$a['joined'], $a['id']] <=> [$b['joined'], $b['id']]);
        $rows = [];

        foreach ($people as $person) {
            $unit = $demo->companies[$person['unit']];
            $source = $unit['prefix'] === null ? $unit['parent'] : $unit['id'];
            $numbers[$source] = ($numbers[$source] ?? 0) + 1;
            $prefix = $demo->companies[$source]['prefix'];
            $joined = $person['joined'];
            $recent = $joined->greaterThan($demo->today->subMonths(6));
            $probationEnds = $person['level'] === 'ceo' ? null : $joined->addMonths($person['country'] === 'SA' ? 3 : 6);
            $married = $demo->chance($person['level'] === 'staff' ? 0.5 : 0.78);
            $iban = $this->iban($person['country']);
            $rows[] = $demo->row(EmployeeProfile::class, [
                'user_id' => $person['id'],
                'employee_no' => $prefix.str_pad((string) $numbers[$source], 4, '0', STR_PAD_LEFT),
                'joined_on' => $joined->toDateString(),
                'probation_ends_on' => $probationEnds?->toDateString(),
                'probation_outcome' => $probationEnds !== null && ! $recent ? 'confirmed' : null,
                'date_of_birth' => $person['dob']->toDateString(),
                'nationality' => $person['nationality'],
                'personal_phone' => $this->phone($person['country']),
                'emergency_contact' => ($married ? 'Spouse' : $demo->pick(['Mother', 'Father', 'Brother', 'Sister'])).', '.$this->phone($person['country']),
                'left_on' => $person['left']?->toDateString(),
                'exit_reason' => $person['left'] === null ? null : 'Resigned: '.$demo->pick(['better offer elsewhere', 'career growth', 'relocation', 'family reasons', 'further study']),
                'exit_type' => $person['left'] === null ? null : 'resignation',
                'resigned_on' => $person['left']?->subMonth()->toDateString(),
                'rehire_eligible' => $person['left'] === null ? null : $demo->chance(0.85),
                'company_id' => $person['unit'],
                'grade_id' => $demo->grades[$person['grade']],
                'cost_centre_id' => $demo->costCentres[$person['company']][$person['dept']] ?? null,
                'designation' => $person['designation'],
                'employment_type' => $person['type'],
                'hr_partner_id' => $hrPartners[$person['unit']] ?? $hrPartners[$person['company']] ?? null,
                'gender' => $person['gender'],
                'marital_status' => $married ? 'married' : 'single',
                'work_email' => $person['work_email'],
                'bank_name' => $iban[0],
                'bank_account' => $iban[1],
            ], $joined->setTime(9, 30)->format('Y-m-d H:i:s'));
        }

        $demo->insert('employee_profiles', $rows);

        foreach ($numbers as $company => $last) {
            DB::table('hr_companies')->where('id', $company)->update(['employee_no_next' => $last + 1]);
        }
    }

    /**
     * The HR person each company's people go to: the head of HR of their own company or branch, else of the company
     * above it, else the group HR director.
     *
     * @return array<int, int>
     */
    private function hrPartners(): array
    {
        $partners = [];

        foreach ($this->demo->people as $person) {
            if ($person['active'] && $person['dept'] === 'Human Resources' && in_array($person['level'], ['head', 'exec'], true)) {
                $partners[$person['unit']] = $person['id'];
            }
        }

        foreach ($this->demo->companies as $id => $company) {
            $partners[$id] ??= $partners[$company['parent'] ?? 0] ?? $this->demo->personas['chief'];
        }

        return $partners;
    }

    /** @return array{0: string, 1: string} A made-up bank and account number in the country's format. */
    private function iban(string $country): array
    {
        $demo = $this->demo;
        $digits = fn (int $length): string => implode('', array_map(fn (): int => $demo->rand(0, 9), range(1, $length)));

        return match ($country) {
            'AE' => [$demo->pick(['Emirates Gulf Bank', 'First Desert Bank', 'Union National Savings']), 'AE'.$digits(2).' 0'.$digits(2).' '.$digits(16)],
            'SA' => [$demo->pick(['Riyadh Capital Bank', 'Arabian National Bank', 'Najd Commercial Bank']), 'SA'.$digits(2).' '.$digits(20)],
            'GB' => [$demo->pick(['Thames Bank', 'Northern Counties Bank', 'Albion Savings']), 'GB'.$digits(2).' TMBK '.$digits(14)],
            'IN' => [$demo->pick(['Deccan National Bank', 'Indus Commercial Bank', 'Kaveri Bank']), $digits(12).' IFSC DNBK0'.$digits(6)],
            'SG' => [$demo->pick(['Straits Commercial Bank', 'Lion City Bank']), $digits(3).'-'.$digits(6).'-'.$digits(3)],
            default => [$demo->pick(['Rheinland Sparbank', 'Hanse Volksbank', 'Main Handelsbank']), 'DE'.$digits(2).' '.$digits(18)],
        };
    }

    private function phone(string $country): string
    {
        $demo = $this->demo;

        return match ($country) {
            'AE' => '+971 5'.$demo->rand(0, 8).' '.$demo->rand(100, 999).' '.$demo->rand(1000, 9999),
            'SA' => '+966 5'.$demo->rand(0, 9).' '.$demo->rand(100, 999).' '.$demo->rand(1000, 9999),
            'GB' => '+44 7700 900'.str_pad((string) $demo->rand(0, 999), 3, '0', STR_PAD_LEFT),
            'IN' => '+91 9'.$demo->rand(1000, 9999).' '.$demo->rand(10000, 99999),
            'SG' => '+65 9'.$demo->rand(100, 999).' '.$demo->rand(1000, 9999),
            default => '+49 15'.$demo->rand(1, 9).' '.$demo->rand(1000000, 9999999),
        };
    }

    /**
     * The monthly pay of a person in their company's currency today, split into basic, housing, transport and other
     * the way the country usually splits it.
     *
     * @param  array<string, mixed>  $person
     * @return array{currency: string, basic: float, housing: float|null, transport: float|null, other: float|null}
     */
    public static function payOf(Demo $demo, array $person, float $factor = 1.0): array
    {
        $company = $demo->companies[$person['unit']];
        [$level, $rate] = self::COUNTRY_PAY[$company['country']];
        $usd = self::GRADE_PAY[$person['grade']] * $level * $factor;

        if ($company['currency'] === 'USD') {
            $rate = 1.0;
        }

        $gross = $usd * $rate;
        $round = fn (float $amount): float => $amount >= 10000 ? round($amount / 100) * 100 : round($amount / 10) * 10;
        $split = match ($company['country']) {
            'AE', 'SA' => [0.6, 0.25, 0.1, 0.05],
            'IN' => [0.5, 0.2, 0.05, 0.25],
            'SG' => [0.95, null, 0.05, null],
            default => [0.92, null, null, 0.08],
        };

        return [
            'currency' => $company['currency'],
            'basic' => $round($gross * $split[0]),
            'housing' => $split[1] === null ? null : $round($gross * $split[1]),
            'transport' => $split[2] === null ? null : $round($gross * $split[2]),
            'other' => $split[3] === null ? null : $round($gross * $split[3]),
        ];
    }

    /** Pay history: what a person started on, and this year's increment for those who were here before it. */
    private function pay(): void
    {
        $demo = $this->demo;
        $increment = $demo->today->month >= 4 ? $demo->today->startOfYear()->addMonths(3) : $demo->today->subYear()->startOfYear()->addMonths(3);
        $hr = $demo->personas['chief'];
        $rows = [];

        foreach ($demo->people as $person) {
            $variation = 0.9 + $demo->rand(0, 20) / 100;
            $current = self::payOf($demo, $person, $variation);
            $before = $person['joined']->lessThan($increment) && ($person['left'] === null || $person['left']->greaterThan($increment));

            if ($before) {
                $start = self::payOf($demo, $person, $variation * 0.94);
                $rows[] = $demo->row(EmployeePay::class, $this->payRow($person['id'], $person['joined'], $start, 'Starting pay', $hr), $person['joined']->format('Y-m-d 10:00:00'));
                $rows[] = $demo->row(EmployeePay::class, $this->payRow($person['id'], $increment, $current, 'Annual increment', $hr), $increment->subDays(10)->format('Y-m-d 10:00:00'));
            } else {
                $rows[] = $demo->row(EmployeePay::class, $this->payRow($person['id'], $person['joined'], $current, 'Starting pay', $hr), $person['joined']->format('Y-m-d 10:00:00'));
            }
        }

        $demo->insert('employee_pay', $rows);
    }

    /**
     * @param  array{currency: string, basic: float, housing: float|null, transport: float|null, other: float|null}  $pay
     * @return array<string, mixed>
     */
    private function payRow(int $userId, CarbonImmutable $from, array $pay, string $reason, int $by): array
    {
        $money = fn (?float $amount): ?string => $amount === null ? null : number_format($amount, 2, '.', '');

        return [
            'user_id' => $userId, 'effective_on' => $from->toDateString(), 'currency' => $pay['currency'],
            'basic' => $money($pay['basic']), 'housing' => $money($pay['housing']), 'transport' => $money($pay['transport']),
            'other' => $money($pay['other']), 'reason' => $reason, 'created_by' => $by,
        ];
    }

    private function dependants(): void
    {
        $demo = $this->demo;
        $rows = [];

        foreach ($demo->people as $person) {
            if (! $person['active'] || ! $demo->chance(0.45)) {
                continue;
            }

            $spouse = Names::draw($demo, $person['nationality'], $person['gender'] === 'female' ? 'male' : 'female');
            $rows[] = $demo->row(EmployeeDependant::class, [
                'user_id' => $person['id'], 'name' => $spouse['first'].' '.$person['last'], 'relation' => 'spouse',
                'date_of_birth' => $person['dob']->addDays($demo->rand(-1500, 1500))->toDateString(), 'is_nominee' => true,
            ]);

            for ($i = 0, $children = $demo->rand(0, 3); $i < $children; $i++) {
                $child = Names::draw($demo, $person['nationality'], $demo->chance(0.5) ? 'female' : 'male');
                $rows[] = $demo->row(EmployeeDependant::class, [
                    'user_id' => $person['id'], 'name' => $child['first'].' '.$person['last'], 'relation' => 'child',
                    'date_of_birth' => $demo->today->subDays($demo->rand(200, 6500))->toDateString(), 'is_nominee' => false,
                ]);
            }
        }

        $demo->insert('employee_dependants', $rows);
    }

    /**
     * Passports for everyone, visas or work permits for those working outside their own country, Emirates IDs and
     * medical cover in the UAE and Saudi Arabia. A set number expire within sixty days, and a few already have.
     */
    private function documents(): void
    {
        $demo = $this->demo;
        $citizens = ['AE' => 'Emirati', 'SA' => 'Saudi', 'GB' => 'British', 'IN' => 'Indian', 'SG' => 'Singaporean', 'DE' => 'German'];
        $free = ['GB' => ['Irish'], 'DE' => ['Austrian', 'Italian', 'Spanish', 'Greek', 'French', 'Dutch', 'Polish'], 'SG' => [], 'IN' => [], 'AE' => [], 'SA' => []];
        $docs = [];

        foreach ($demo->people as $person) {
            if (! $person['active']) {
                continue;
            }

            $country = $person['country'];
            $local = $citizens[$country] === $person['nationality'] || in_array($person['nationality'], $free[$country], true);
            $docs[] = [$person['id'], 'passport', 'P'.$demo->rand(1000000, 9999999), $demo->today->addDays($demo->rand(120, 9 * 365))];

            if (! $local) {
                $docs[] = [$person['id'], 'visa', ($country === 'AE' ? '201/' : 'WP-').$demo->rand(2019, 2026).'/'.$demo->rand(100000, 999999), $demo->today->addDays($demo->rand(90, 3 * 365))];
            }

            if ($country === 'AE') {
                $docs[] = [$person['id'], 'emirates_id', '784-'.$person['dob']->year.'-'.$demo->rand(1000000, 9999999).'-'.$demo->rand(1, 9), $demo->today->addDays($demo->rand(90, 3 * 365))];
            }

            if (in_array($country, ['AE', 'SA'], true)) {
                $docs[] = [$person['id'], 'medical_insurance', 'MED-'.$demo->rand(10000000, 99999999), $demo->today->addDays($demo->rand(70, 365))];
            }
        }

        $indexes = array_keys($docs);
        $demo->shuffle($indexes);
        $soon = $demo->scaled(60, 6);
        $expired = $demo->scaled(15, 2);

        foreach (array_slice($indexes, 0, $soon) as $index) {
            $docs[$index][3] = $demo->today->addDays($demo->rand(1, 60));
        }

        foreach (array_slice($indexes, $soon, $expired) as $index) {
            $docs[$index][3] = $demo->today->subDays($demo->rand(1, 75));
        }

        $rows = [];

        foreach ($docs as [$userId, $kind, $number, $expires]) {
            $left = (int) $demo->today->diffInDays($expires, false);
            $stage = match (true) {
                $left < 0 => 'expired',
                $left <= 7 => '7',
                $left <= 30 => '30',
                $left <= 60 => '60',
                default => null,
            };
            $rows[] = $demo->row(EmployeeDocument::class, [
                'user_id' => $userId, 'kind' => $kind, 'number' => $number, 'expires_on' => $expires->toDateString(),
                'alert_stage' => $stage, 'created_by' => $demo->personas['chief'],
            ], $demo->people[$userId]['joined']->addDays(3)->format('Y-m-d 11:00:00'));
        }

        $demo->insert('employee_documents', $rows);
    }

    /**
     * The personas' grants, and four more: country HR for India and Germany, branch HR for Jeddah and a viewer for
     * Singapore. Each holder heads HR (or the country) where the grant applies.
     */
    private function grants(): void
    {
        $demo = $this->demo;
        $admin = $demo->personas['admin'];
        $headOf = fn (string $code, string $department): ?int => $this->find(fn (array $person): bool => $person['active'] && $person['unit'] === $demo->codes[$code] && $person['dept'] === $department && $person['level'] === 'head');
        $countryHead = fn (string $code): ?int => $this->find(fn (array $person): bool => $person['unit'] === $demo->codes[$code] && $person['level'] === 'country');
        $grants = [
            [$demo->personas['country'], HrAccessGrant::HR, HrAccessGrant::COUNTRY, 'AE', null, true],
            [$demo->personas['company'], HrAccessGrant::HR, HrAccessGrant::COMPANY, null, $demo->codes['MSA'], false],
            [$demo->personas['viewer'], HrAccessGrant::VIEWER, HrAccessGrant::COUNTRY, 'GB', null, false],
            [$headOf('MTI', 'Human Resources'), HrAccessGrant::HR, HrAccessGrant::COUNTRY, 'IN', null, true],
            [$headOf('MDE', 'Human Resources'), HrAccessGrant::HR, HrAccessGrant::COUNTRY, 'DE', null, true],
            [$headOf('MSA-JED', 'Human Resources'), HrAccessGrant::HR, HrAccessGrant::COMPANY, null, $demo->codes['MSA-JED'], false],
            [$countryHead('MAP'), HrAccessGrant::VIEWER, HrAccessGrant::COUNTRY, 'SG', null, false],
        ];
        $rows = [];

        foreach ($grants as [$userId, $capability, $level, $country, $companyId, $pay]) {
            if ($userId === null) {
                continue;
            }

            $rows[] = $demo->row(HrAccessGrant::class, [
                'user_id' => $userId, 'capability' => $capability, 'level' => $level, 'country' => $country,
                'company_id' => $companyId, 'sees_pay' => $pay, 'created_by' => $admin,
            ], $demo->today->subMonths(2)->format('Y-m-d 10:00:00'));

            if ($capability === HrAccessGrant::HR && $demo->people[$userId]['role'] !== Role::HumanResources) {
                DB::table('users')->where('id', $userId)->update(['role' => Role::HumanResources->value]);
                $demo->people[$userId]['role'] = Role::HumanResources;
            }

            $demo->hrFor[$companyId ?? $demo->people[$userId]['unit']] = $userId;
        }

        $demo->insert('hr_access_grants', $rows);
        $demo->hrFor[0] = $demo->personas['chief'];
    }
}
