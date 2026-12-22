<?php

namespace App\Hr\Guide;

use App\Edition\HrSidebar;
use App\Hr\HrAccess;
use App\Hr\HrPages;
use App\Hr\HrSections;
use App\Models\User;

/**
 * The guide to the People area: one entry for each page, saying what it is for, who uses it and how, with a picture
 * of the page taken from the sample company. A person is shown only the entries of the pages they may open, in the
 * order and under the headings of the sidebar. A picture is a file in public/assets/images/hr-guide named after the
 * entry; an entry whose picture is missing is shown without one. A part of a sentence written as [[section|text]] is
 * shown only while that section of HR Centre is on (App\Hr\HrSections), so the guide never speaks of a section HR
 * has turned off. A step starting "hr:" is shown only to HR, and one starting "lead:" only to HR and people with a
 * team, so an employee reads only what they can do.
 */
class HrGuide
{
    /** @var array<string, array{image: string, summary: string, who: string, steps: list<string>, tip?: string}> By the page's route name. */
    public const ENTRIES = [
        'hr.index' => [
            'image' => 'hr-centre',
            'summary' => 'Your starting page. It gathers what waits for you and what is yours: requests to decide, your leave balance[[attendance|, your attendance this month]] and shortcuts to ask for something.',
            'who' => 'Everyone. Managers and HR also see what waits for their decision.',
            'steps' => [
                'lead:Read "Waiting for your decision" first: approve or decline each row there, with a note when you decline.',
                'Ask for leave from the leave card: pick the type and dates, and the page counts the working days for you.',
                'Follow your own requests further down; each shows who it is waiting for.',
                'lead:Going away? In "While you are away", name a colleague to decide for you between two dates. Your team\'s leave[[travel|, trips, expense claims]][[attendance|, attendance explanations]] then wait for them too, and each decision they take shows it was on your behalf. End it early from the same card.',
                'Named to decide for someone? "Deciding for others" says for whom and until when; their team\'s leave appears with yours to decide[[attendance|, and their attendance explanations are decided there]].',
            ],
            'tip' => 'The number beside HR Centre in the menu is how many things wait for you. A delegate never decides their own request, and HR work, pay and second approvals of money are never passed on.',
        ],
        'hr.attendance.index' => [
            'image' => 'attendance',
            'summary' => 'Arrival and leaving times from the door scanner, a phone clock-in or another time clock, day by day, with late starts, missing scans, overtime and your shifts.',
            'who' => 'Everyone sees their own days and shifts. Managers see and roster their team; HR and viewers see the people in their part of the group.',
            'steps' => [
                'Pick the month to see each day\'s first time in and last time out, and under My shifts the shifts of the next two weeks.',
                'Where HR has turned it on, clock in and out from your phone at your site. Your location is read only at that moment and seen only by you and your HR.',
                'Explain a late start or a missing scan on the day itself; your manager or HR accepts or declines the explanation.',
                'lead:Managers and HR set shifts on the Roster page: a weekly pattern, single days, or a copy of last week, then publish so each person is told.',
                'hr:HR uploads the scanner file or another time clock\'s file, sets the clock-in site and the overtime rates, then reviews exceptions and overtime.',
            ],
            'tip' => 'With no shift rostered a day follows the company\'s office hours. A night shift that ends the next morning counts on the day it started.',
        ],
        'hr.travel.index' => [
            'image' => 'travel-and-expenses',
            'summary' => 'Business trips and expense claims: ask for a trip, see what you are entitled to, then claim what you spent with receipts.',
            'who' => 'Everyone asks and claims. Managers approve their team; HR approves for payment and keeps the travel policy.',
            'steps' => [
                'Ask for a trip with its purpose, city, country and dates. Ask early: a trip with less notice than the policy sets needs an urgent reason.',
                'After the trip, open a claim, add each expense with its receipt, and submit it.',
                'Your manager approves first, then HR approves for payment and chooses how it is paid.',
            ],
            'tip' => 'HR for the whole group sets daily allowances, hotel limits, flight class and the notice period in the Travel policy card.',
        ],
        'hr.requests.index' => [
            'image' => 'hr-requests',
            'summary' => 'Questions and requests to HR, each with its own thread: a salary certificate, a letter, a correction to your file, or a resignation.',
            'who' => 'Everyone asks. HR answers the requests of the people in their part of the group.',
            'steps' => [
                'Choose the kind of request and describe what you need.',
                'Reply in the thread when HR asks for more; you are told when it is answered.',
                'Resignation and exit has its own tab, with the notice period and the hand-over checklist.',
            ],
        ],
        'hr.policies.index' => [
            'image' => 'policies',
            'summary' => 'The company\'s policies in one place, each with the version in force and a record of who has read and signed it.',
            'who' => 'Everyone reads and signs. HR publishes policies and follows up on who has not signed.',
            'steps' => [
                'Open a policy to read it, then sign to confirm you have read it.',
                'hr:HR publishes a new version when a policy changes; everyone it applies to is asked to sign again.',
                'hr:HR opens "People" on a policy to see who has signed and to remind the rest.',
            ],
        ],
        'hr.people.file' => [
            'image' => 'my-file',
            'summary' => 'Your employee file: personal and job details, documents with their expiry dates, leave, and your history with the company.',
            'who' => 'Everyone sees their own file. HR sees the files of the people they look after; pay is shown only to those allowed to see pay.',
            'steps' => [
                'Check your details and tell HR through HR requests when something is wrong.',
                'Upload a renewed passport, visa or ID under Documents; the expiry date drives the reminders.',
                'HR keeps job, grade, company and reporting line up to date through Movements, so changes are approved and dated.',
                'Company assets lists the laptop, phone, card or vehicle you hold; hand them back to HR when you leave.',
            ],
        ],
        'hr.performance.index' => [
            'image' => 'performance',
            'summary' => 'Goals and reviews: set goals for the period, write your self-review, and see your manager\'s review once it is shared.',
            'who' => 'Everyone has their own goals and reviews. Managers review their team; HR runs the cycle and the calibration.',
            'steps' => [
                'Agree your goals with your manager at the start of the period.',
                'When the review opens, write your self-review against each goal.',
                'Your manager adds their review and rating; HR calibrates ratings across teams before they are shared.',
            ],
        ],
        'hr.learning.index' => [
            'image' => 'learning',
            'summary' => 'Courses assigned to you and courses you may take, with due dates and what you have completed.',
            'who' => 'Everyone learns. HR creates courses and assigns them to people, teams or companies.',
            'steps' => [
                'Open a course from your list and work through it before its due date.',
                'Mark it complete, or pass its check, to add it to your record.',
                'hr:HR sees completion by course and by team, and reminds people who are late.',
            ],
        ],
        'hr.surveys.index' => [
            'image' => 'surveys',
            'summary' => 'Short surveys from HR: how things are going, feedback after an event, or a regular pulse.',
            'who' => 'Everyone answers. HR writes surveys and reads the results.',
            'steps' => [
                'Answer a survey that is open for you; it takes a few minutes.',
                'hr:HR chooses who a survey goes to and when it closes.',
                'Results are shown in total, not by person, for surveys marked anonymous.',
            ],
        ],
        'hr.recognition.index' => [
            'image' => 'recognition',
            'summary' => 'Say thank you in public: recognise a colleague for something they did, against one of the company\'s values.',
            'who' => 'Everyone gives and receives recognition.',
            'steps' => [
                'Pick a colleague, choose the value it shows, and say what they did.',
                'It appears on the wall for others to see.',
            ],
        ],
        'hr.office.index' => [
            'image' => 'live-office',
            'summary' => 'Each office on its own floor plan. Today shows who is in, who started late, who is on leave and who is travelling; Office layout shows who sits where.',
            'who' => 'HR and viewers see Today for the offices in their part of the group. Everyone sees the layout of their own office.',
            'steps' => [
                'Choose a site to see its floor. Select a person to see when they came in.',
                'Step back through earlier days, or replay a day, with the arrows above the floor.',
                'hr:HR opens Office layout to seat people: drag a person onto a desk, or move desks and rooms with Arrange layout.',
            ],
            'tip' => 'Arrival comes from the first door scan. Movement on the floor is an illustration; nothing tracks where people are.',
        ],
        'hr.org-chart.index' => [
            'image' => 'org-chart',
            'summary' => 'Who reports to whom, as a tree you open one level at a time: each person with their job title, company and how many people report to them.',
            'who' => 'Everyone. You see your own line up to the top and the colleagues who share your manager; managers also see everyone below them; HR and viewers see their part of the group.',
            'steps' => [
                'Open a person with the + button to see the people who report to them.',
                'Type a name in Find a person: the chart opens every level down to them and marks them.',
                'hr:HR and viewers can narrow the chart to one company and its branches.',
            ],
            'tip' => 'Reporting lines come from each person\'s manager on their file, so a change made through Movements shows here on its date.',
        ],
        'hr.calendar.index' => [
            'image' => 'team-calendar',
            'summary' => 'Who is away and when: approved leave[[travel|, trips]] and public holidays for your team or your part of the group.',
            'who' => 'Managers, HR and viewers.',
            'steps' => [
                'Move between months and filter by company or team.',
                'lead:Check the calendar before approving leave, to see who else is away on those days.',
            ],
        ],
        'hr.reports.index' => [
            'image' => 'reports',
            'summary' => 'Ready-made figures, a dashboard of charts, and reports you build yourself from people, leave[[attendance|, attendance]], movements, documents[[travel|, travel]][[hiring|, hiring]][[learning|, learning]] data.',
            'who' => 'Managers for their team; HR and viewers for their part of the group. Each person always sees only their own people, even in a report someone shared.',
            'steps' => [
                'Figures: set the day the figures are read as at, then download them as Excel or CSV.',
                'Dashboard: headcount, joiners and leavers, attrition, leave, absence and lateness, expiring documents and open requisitions at a glance.',
                'My reports: choose what each row is about, tick the columns, add filters and conditions, and group rows to count, add up or average them.',
                'Save a report, share it with HR, pin a grouped one to your dashboard, or schedule it weekly or monthly to get the file in your bell.',
            ],
        ],
        'hr.hiring.index' => [
            'image' => 'hiring',
            'summary' => 'Hiring from request to first day: ask for a position, collect candidates, interview, make an offer and start onboarding.',
            'who' => 'Hiring managers, interviewers and HR.',
            'steps' => [
                'Raise a requisition for the position; it is approved before hiring starts.',
                'Add candidates and move each through the stages; interviewers record their scorecards.',
                'Make the offer. When it is accepted, HR starts onboarding, which creates the employee file and the first-day checklist.',
            ],
        ],
        'hr.people.index' => [
            'image' => 'people-directory',
            'summary' => 'Everyone in your part of the group. Search and filter by country, company, branch or department, and open any file.',
            'who' => 'HR and viewers.',
            'steps' => [
                'Search by name or employee number, or narrow the list with the filters.',
                'Open a person to see their file.',
                'Download the list you have filtered as a spreadsheet.',
            ],
        ],
        'hr.world.index' => [
            'image' => 'world-map',
            'summary' => 'The whole group on a globe: where people are based, by country and city, with who is on leave[[travel| or travelling]] today.',
            'who' => 'HR for the whole group and administrators.',
            'steps' => [
                'Drag the globe to turn it and scroll to zoom; choose Flat map to see every country at once.',
                'Narrow the people with the filters, or choose a city to see who is based there and its local time.',
                'Play the tour to visit each city in turn, or go full screen for a meeting.',
                'Download the view as a picture: it carries the filters you chose and the figures for them.',
            ],
            'tip' => 'A person is shown at the city of the company or branch on their file. Nothing here tracks where anyone is.',
        ],
        'hr.group.index' => [
            'image' => 'group',
            'summary' => 'The whole group when this install is the head office: its own figures together with those of every linked subsidiary, a combined people directory, leave and attendance by install, and pay where both sides agreed to share it.',
            'who' => 'HR for the whole group and administrators of a head office. Pay is shown only to those who see pay for the whole group.',
            'steps' => [
                'Read the headcount and the joiners and leavers by month for the whole group, then the table that splits them by install.',
                'Search the combined directory by name, email or job title, or narrow it to one install or company. Each person is labelled with the install they belong to; download it for Excel or as CSV.',
                'Check how fresh each install\'s figures are: every section says when its data last arrived.',
                'Subsidiaries choose what they share on their own Linked installs page; a section they do not share stays empty here.',
            ],
            'tip' => 'Nothing here is a staff account or an employee file of this install. A subsidiary\'s people are changed only at their own install.',
        ],
        'hr.setup.index' => [
            'image' => 'setup-guide',
            'summary' => 'The checklist for getting HR running in a new company: structure, people, leave rules, documents, the door scanner and the rest, in order.',
            'who' => 'HR and administrators.',
            'steps' => [
                'Work down the steps; each opens the page where the work is done.',
                'Mark a step done when it is, or skip one that does not apply.',
                'The bar at the top of HR pages shows how far you are until setup is complete.',
            ],
        ],
        'hr.organisation.index' => [
            'image' => 'organisation',
            'summary' => 'The shape of the group: countries, companies and their branches, and who does HR for each part.',
            'who' => 'HR for the group, and administrators.',
            'steps' => [
                'Add a company or branch with its country, currency, working week and time zone.',
                'Give someone HR access for the whole group, a country, or one company and its branches, and choose whether they see pay.',
                'Give a country or general manager read-only access to their own part.',
                'On the Positions tab, add budgeted seats per company and department; the table shows budget, filled and vacant, and each person\'s file names the position they fill.',
                'On the Assets tab, add laptops, phones, SIMs, access cards and vehicles, issue them to people and take them back; "Held by leavers" shows what is still out, and a leaver\'s final settlement waits until it is back or written off.',
            ],
            'tip' => 'Access set here decides what every other page shows that person. Positions are optional: a company that keeps none sees no change.',
        ],
        'hr.movements.index' => [
            'image' => 'movements',
            'summary' => 'Changes to a person\'s job: promotion, transfer to another company or branch, a new manager, a change of grade or pay.',
            'who' => 'HR. A second person approves each change before it takes effect.',
            'steps' => [
                'Raise a movement for a person with the change and the date it starts.',
                'The person\'s own HR, or group HR, approves it.',
                'On the start date the file changes, and the history keeps the old and new values.',
                'Where positions are kept, a transfer or promotion can also move the person to another position.',
                'On the Probation tab, see the probations ending in the next 30 days and those overdue. The manager recommends confirm, extend or do not confirm; someone else in HR approves, and "do not confirm" leads to the exit page.',
            ],
        ],
        'hr.leave-rules.index' => [
            'image' => 'leave-rules',
            'summary' => 'The leave each country and company gives: types of leave, days a year, how they build up, what carries over, and public holidays.',
            'who' => 'HR.',
            'steps' => [
                'Set the leave types and yearly days for a country, then adjust for a company where it differs.',
                'Set carry-over and the notice needed for each type.',
                'Keep the public holidays of each country up to date; leave requests skip them when counting days.',
                'Open Approvals (linked at the top) to choose, per company, the steps leave goes through (line manager, manager\'s manager, department head, HR, a named person, each optionally only for longer leave), when the department head approves a trip, and after how many working days a waiting request is reminded and escalated.',
                'Approvals also lists who decides for whom while someone is away, for the people you look after; end a delegation there or name one for someone.',
                'Mark a kind of leave "can be paid out" to let HR with access to pay record days paid instead of taken; a second person approves and the next pay run pays them.',
            ],
            'tip' => 'With nothing set on Approvals, every request is approved as it always was. HR of a company changes only that company\'s settings; the group default is HR for the whole group\'s.',
        ],
        'hr.rewards.index' => [
            'image' => 'rewards',
            'summary' => 'Pay structure and pay decisions: grades and salary ranges, the yearly pay review, bonuses, and where each person sits in their range.',
            'who' => 'HR with access to pay.',
            'steps' => [
                'Keep the salary range for each grade up to date.',
                'Run the pay review: the budget and the proposed increases by team, approved by a second person.',
                'Run a bonus round the same way.',
            ],
        ],
        'hr.payroll.index' => [
            'image' => 'payroll',
            'summary' => 'Each month\'s payroll, prepared and checked: pay, unpaid leave, overtime, approved expenses, joiners, leavers, final settlements and loans, worked out to net pay with payslips and bank files, or handed to an outside provider.',
            'who' => 'HR with access to pay.',
            'steps' => [
                'Under Pay components, choose whether a company\'s payroll is worked out here and set its earnings, deductions and employer costs.',
                'Open the month\'s run for a company and review each person\'s gross-to-net breakdown.',
                'A second person checks the run; then download the WPS file, bank advice and journal.',
                'Mark it paid: each person is told their payslip is ready.',
            ],
            'tip' => 'A company can still use an outside provider: its run then gathers the inputs only. Statutory tables and tax (GPSSA, GOSI, PASI) are not built in; enter a pension or social insurance as a percentage component.',
        ],
    ];

    public function __construct(private readonly HrPages $pages) {}

    /** The text with each [[section|part]] kept while that section is on, and left out while it is off. */
    public static function words(string $text, HrSections $sections): string
    {
        return (string) preg_replace_callback('/\[\[([a-z_]+)\|(.*?)\]\]/', fn (array $part): string => $sections->isOn($part[1]) ? $part[2] : '', $text);
    }

    /**
     * The entries this person may read, under the sidebar's headings.
     *
     * @return array<string, array{label: string, entries: list<array{route: string, label: string, anchor: string, url: string, image: ?string, summary: string, who: string, steps: list<string>, tip: ?string}>}>
     */
    public function for(User $user): array
    {
        $guide = [];
        // Read afresh for each call: which sections are on may have changed since this object was made.
        $sections = app(HrSections::class);
        $words = fn (string $text): string => self::words($text, $sections);
        $isHr = app(HrAccess::class)->manages($user);
        $leads = $isHr || User::query()->where('reports_to_id', $user->id)->where('is_active', true)->exists();
        $forReader = fn (array $steps): array => array_values(array_filter(array_map(function (string $step) use ($isHr, $leads): ?string {
            if (str_starts_with($step, 'hr:')) {
                return $isHr ? substr($step, 3) : null;
            }

            if (str_starts_with($step, 'lead:')) {
                return $leads ? substr($step, 5) : null;
            }

            return $step;
        }, $steps)));

        foreach ($this->pages->groupedFor($user) as $key => $group) {
            $entries = [];

            foreach ($group['pages'] as $page) {
                $entry = self::ENTRIES[$page['route']] ?? null;

                if ($entry === null) {
                    continue;
                }

                $file = 'assets/images/hr-guide/'.$entry['image'].'.webp';
                $entries[] = [
                    'route' => $page['route'],
                    'label' => $page['label'],
                    'anchor' => 'guide-'.$entry['image'],
                    'url' => HrPages::url($page, $user),
                    'image' => is_file(public_path($file)) ? asset($file).'?v='.filemtime(public_path($file)) : null,
                    'summary' => $words($entry['summary']),
                    'who' => $words($entry['who']),
                    'steps' => array_map($words(...), $forReader($entry['steps'])),
                    'tip' => isset($entry['tip']) ? $words($entry['tip']) : null,
                ];
            }

            if ($entries !== []) {
                // The sidebar names its sections itself; the guide uses the names the reader sees there.
                $guide[$key] = ['label' => HrSidebar::SECTIONS[$key] ?? $group['label'], 'entries' => $entries];
            }
        }

        return $guide;
    }
}
