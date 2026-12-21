<?php

use App\Demo\HrmsDemo;
use App\Hr\Integrations\WebhookEvents;
use Illuminate\Support\Facades\Schedule;

// A nightly copy of the database, kept on this server and, encrypted, in the cloud bucket (see hr:backup-database).
// It runs before the nightly jobs that rewrite many records, so a bad run can be undone from that morning's copy.
Schedule::command('hr:backup-database')->dailyAt('01:30')->withoutOverlapping(60);

// HR webhook deliveries (App\Jobs\Hr\DeliverWebhook) wait on a queue of their own; one bounded worker a minute sends
// them, and a failed attempt waits there for its next try. Nothing is ever sent to the outside unless HR added an endpoint.
Schedule::command('queue:work database --queue='.WebhookEvents::QUEUE.' --stop-when-empty --max-time=50 --timeout=55')
    ->name('hr-webhooks-worker')->createMutexNameUsing('hr-webhooks-worker')->everyMinute()->runInBackground()->withoutOverlapping(3);

// Staff documents close to expiry and probations about to end, in the bell of the person, their manager and HR.
Schedule::command('hr:alerts')->dailyAt('08:15')->timezone('Asia/Dubai')->withoutOverlapping(30);

// Policies waiting for a signature: important ones every seven days, yearly ones when the signature runs out, and a
// new joiner's policy pack once. The bell only.
Schedule::command('hr:policy-reminders')->dailyAt('08:30')->timezone('Asia/Dubai')->withoutOverlapping(30);

// Onboarding surveys at day 30 and day 90 after joining (joiner, buddy, manager) and the exit survey, each sent once.
Schedule::command('hr:surveys')->dailyAt('08:45')->timezone('Asia/Dubai')->withoutOverlapping(30);

// HR requests past their first-reply or resolution target: the handlers of that queue are told once per target, during
// office hours. The same run closes requests resolved more than a week ago.
Schedule::command('hr:request-escalations')->weekdays()->hourly()->between('09:00', '18:00')->timezone('Asia/Dubai')->withoutOverlapping(30);

// Requests waiting at a manager step (leave, trips, expense claims, attendance explanations): the manager is reminded,
// and the request escalated, after the working days HR set for the company on Leave rules → Approvals. Off until set.
Schedule::command('hr:approval-reminders')->dailyAt('08:40')->timezone('Asia/Dubai')->withoutOverlapping(30);

// Approved staff movements (transfers, promotions, pay changes, rehires) reach the staff file on their effective date.
Schedule::command('hr:apply-movements')->dailyAt('00:20')->timezone('Asia/Dubai')->withoutOverlapping(30);

// The day after a last working day the account is disabled, only when HR has turned that on (Resignation & exit page).
Schedule::command('hr:exits')->dailyAt('00:30')->timezone('Asia/Dubai')->withoutOverlapping(30);

// HR reports on a weekly or monthly schedule: each person named gets one bell notice per period with a link to the report.
Schedule::command('hr:reports')->dailyAt('07:30')->timezone('Asia/Dubai')->withoutOverlapping(30);

// Saved HR reports on their owner's weekly or monthly schedule: each run is made with the owner's own scope, kept as a
// private file for a fortnight, and the owner is told in the bell with a link to download it. Old files are deleted.
Schedule::command('hr:saved-reports')->dailyAt('07:40')->timezone('Asia/Dubai')->withoutOverlapping(30);

// Appraisal steps due in 7, 3 and 1 days (goals, check-in, self and manager ratings, calibration): the people with the
// step still open are told once each, in the bell.
Schedule::command('hr:appraisal-reminders')->dailyAt('08:50')->timezone('Asia/Dubai')->withoutOverlapping(30);

// Learning: mandatory and first-week courses assigned, renewals given again, and overdue courses reminded at most once
// every seven days per person and course. The bell only.
Schedule::command('hr:learning')->dailyAt('09:00')->timezone('Asia/Dubai')->withoutOverlapping(30);

// Yesterday's attendance digest (absences not explained, late arrivals, missing punch-outs) for HR and managers, in the
// bell. Normally sent by the first scanner import with yesterday's data; this is the backstop. Once per day.
Schedule::command('hr:attendance-digest')->weekdays()->dailyAt('10:30')->timezone('Asia/Dubai')->withoutOverlapping(30);

// Staff document scans uploaded in bulk and left unfiled for more than two days are deleted with their files, including
// those of an uploader who has since left. The page also prunes on each visit; this covers the days nobody opens it.
Schedule::command('hr:document-uploads:prune')->dailyAt('03:40')->timezone('Asia/Dubai')->withoutOverlapping(30);

// Linked installs (App\Hr\Links): each subsidiary sends what changed to its head office every fifteen minutes, and
// everything at night so the head office can drop what no longer exists here. Waiting link messages are retried.
// The sync runs on the HR webhook queue, whose worker runs every minute. Nothing is sent from the demo.
Schedule::command('hr:links-sync')->everyFifteenMinutes()->withoutOverlapping(15);
Schedule::command('hr:links-sync', ['--full'])->dailyAt('02:40')->timezone('Asia/Dubai')->withoutOverlapping(60);

// The HRMS demo (App\Demo\HrmsDemo) is put back to new every night, so a visitor's changes never outlive the day.
// It has its own database; nothing of the live system is touched.
Schedule::command('hr:demo:build')->dailyAt('04:10')->timezone('Asia/Dubai')->withoutOverlapping(60)
    ->skip(fn (): bool => ! HrmsDemo::enabled());
