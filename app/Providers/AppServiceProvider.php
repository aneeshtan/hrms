<?php

namespace App\Providers;

use App\Audit\AuditLogger;
use App\Auth\Permissions;
use App\Auth\RolePermissionOverrides;
use App\Auth\SetupLinks;
use App\Demo\HrmsDemo;
use App\Hr\Access\HrScopes;
use App\Hr\Approvals\LeaveCover;
use App\Hr\Hiring\HiringAccess;
use App\Hr\HrAccess;
use App\Hr\Integrations\WebhookTriggers;
use App\Hr\Learning\Courses;
use App\Hr\LeaveStatus;
use App\Hr\Notices\HrNoticeMail;
use App\Hr\Policies\PolicyLibrary;
use App\Hr\Travel\ExpenseClaims;
use App\Mail\MailSendLog;
use App\Mail\StaffActionMail;
use App\Models\Document;
use App\Models\EmployeeDocument;
use App\Models\HrCandidate;
use App\Models\HrCourseStep;
use App\Models\HrDocumentSubmission;
use App\Models\HrExpenseLine;
use App\Models\HrPolicyVersion;
use App\Models\HrSeparation;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Security\DataVault;
use App\Security\ProductionUrls;
use App\Support\PerformanceLog;
use Carbon\CarbonInterface;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Events\Terminating;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\HttpFoundation\Response;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        require_once app_path('Support/helpers.php');

        // A request under /demo/HRMS is served from the demo's own database, brand and session (public/index.php).
        if (HrmsDemo::requested() && HrmsDemo::enabled()) {
            HrmsDemo::activate();
        }

        $this->app->singleton(DataVault::class, fn (): DataVault => DataVault::fromConfig(
            config('hr.data_keys'),
            config('hr.data_key_id'),
        ));

        $this->app->singleton(RolePermissionOverrides::class);
        // Scoped, so a queue worker starts each job with fresh HR scopes.
        $this->app->scoped(HrScopes::class);
        $this->app->singleton(Permissions::class, fn ($app): Permissions => new Permissions(
            config('permissions.roles'),
            config('permissions.actions'),
            $app->make(RolePermissionOverrides::class),
            config('permissions.unassigned', []),
        ));

        $this->app->singleton(SetupLinks::class, fn ($app): SetupLinks => new SetupLinks(
            $app->make(AuditLogger::class),
            (int) config('hr.auth.setup_link_hours'),
        ));

    }

    /**
     * Bootstrap any application services.
     */
    public function boot(Permissions $permissions): void
    {
        // Slow queries and slow pages go to storage/logs/performance-{date}.log; the page check runs after the response
        // has been sent, so nobody waits for it. Both read hr.performance on every call, so the switch works at once.
        $this->app->scoped(PerformanceLog::class);
        DB::listen(fn (QueryExecuted $query) => $this->app->make(PerformanceLog::class)->query($query));
        Event::listen(Terminating::class, fn () => $this->app->make(PerformanceLog::class)->responded());
        $this->app->make(HttpKernel::class)->whenRequestLifecycleIsLongerThan(0, fn (CarbonInterface $startedAt, Request $request, Response $response) => $this->app->make(PerformanceLog::class)->request($startedAt, $request, $response));

        if (! $this->app->runningInConsole()) {
            // Refuse to serve requests without a valid data key rather than failing on first use.
            $this->app->make(DataVault::class);
        }

        if (config('hr.trusted_proxies') !== []) {
            TrustProxies::at(config('hr.trusted_proxies'));
        }

        ProductionUrls::apply();

        // A relation read inside a loop without eager loading fails in development and tests, so an N+1 shows up
        // before it reaches the live site, where the read is allowed and only slow.
        Model::preventLazyLoading(! $this->app->isProduction());

        // Text people type (a request subject, a thank-you, a comment) is printed into Markdown mail; this escapes "["
        // and "<" in every {{ }} there, so it stays text and never becomes a link or an image in a branded email.
        Markdown::withSecuredEncoding();

        Password::defaults(function (): Password {
            $rule = Password::min((int) config('hr.auth.password_min_length'));

            return config('hr.auth.check_breached_passwords') ? $rule->uncompromised() : $rule;
        });

        Relation::enforceMorphMap([
            'employee_document' => EmployeeDocument::class,
            'hr_candidate' => HrCandidate::class,
            'hr_course_step' => HrCourseStep::class,
            'hr_expense_line' => HrExpenseLine::class,
            'hr_policy_version' => HrPolicyVersion::class,
            'hr_separation' => HrSeparation::class,
            'leave_request' => LeaveRequest::class,
            // Notifications are stored against the person they are for.
            'user' => User::class,
        ]);

        $this->configureAuthorization($permissions);
        $this->configureRateLimiting();

        // HR events for outside systems (App\Hr\Integrations\WebhookTriggers): listeners on the records HR already saves.
        WebhookTriggers::register();

        // An HR notice that has reached a person's bell is also emailed to them when HR has turned email notices on.
        Event::listen(NotificationSent::class, function (NotificationSent $event): void {
            if ($event->channel === 'database' && $event->notification instanceof HrNotice && $event->notifiable instanceof User) {
                app(HrNoticeMail::class)->deliver($event->notifiable, $event->notification);
                // A work notice for someone on leave also reaches the colleague covering for them.
                app(LeaveCover::class)->forward($event->notifiable, $event->notification);
            }
        });

        // Only staff action mail (setup links, HR notices) leaves this system. Each message let through is written to
        // the send log, and marked sent once the mail server has taken it.
        $this->app->singleton(MailSendLog::class);
        Event::listen(MessageSending::class, function (MessageSending $event): bool {
            $allowed = StaffActionMail::allows($event->message);

            if ($allowed) {
                app(MailSendLog::class)->attempted($event->message, $event->data);
            }

            return $allowed;
        });
        Event::listen(MessageSent::class, fn () => app(MailSendLog::class)->sent());
    }

    private function configureAuthorization(Permissions $permissions): void
    {
        // A changed role, a disabled account or a new joiner changes who does HR for whom.
        User::saved(static fn () => app(HrScopes::class)->forget());
        User::deleted(static fn () => app(HrScopes::class)->forget());

        // Manage HR follows the HR scope: a role that holds it, or a grant over a country or company (HrScopes).
        Gate::before(fn (User $user, string $ability): ?bool => match (true) {
            $ability === HrAccess::PERMISSION => app(HrScopes::class)->isHr($user),
            $permissions->isPermission($ability) => $permissions->userCan($user, $ability),
            default => null,
        });

        Gate::define('view-document', function (User $user, Document $document) use ($permissions): bool {
            $permission = config('hr.documents.category_permissions')[$document->category] ?? null;

            // The scan of a staff document: the HR people who look after the person, and the person themselves.
            if ($document->category === 'employee_document') {
                $owner = $document->documentable instanceof EmployeeDocument ? $document->documentable->user : null;

                if ($owner !== null) {
                    return $owner->id === $user->id || app(HrAccess::class)->managesPerson($user, $owner);
                }

                // A copy the person sent in themselves and HR has not filed yet: theirs, and their own HR's to check.
                $sender = HrDocumentSubmission::query()->where('document_id', $document->id)->with('user.employeeProfile')->first()?->user;

                return $sender !== null && ($sender->id === $user->id || app(HrAccess::class)->managesPerson($user, $sender));
            }

            // The supporting document of a leave request (a medical certificate): the person, their manager and their HR;
            // a manager's delegate, or the person it was escalated to, only while the request waits for their decision.
            if ($document->category === 'leave_attachment') {
                $leave = $document->documentable instanceof LeaveRequest ? $document->documentable : null;
                $owner = $leave?->user;

                return $owner !== null && (app(HrAccess::class)->canReadPrivate($user, $owner)
                    || ($leave->status === LeaveStatus::Pending && app(HrAccess::class)->canDecide($user, $leave)));
            }

            // A receipt on an expense claim: the person, their manager and their HR; a manager's delegate, or the person
            // it was escalated to, only while the claim waits for their approval.
            if ($document->category === 'hr_expense_receipt') {
                $claim = $document->documentable instanceof HrExpenseLine ? $document->documentable->claim : null;
                $claimant = $claim?->user;

                return $claimant !== null && (app(HrAccess::class)->canReadPrivate($user, $claimant) || app(ExpenseClaims::class)->canApproveAsManager($user, $claim));
            }

            // The written evidence of a termination: the HR people who look after the person, nobody else.
            if ($document->category === 'hr_separation') {
                $owner = $document->documentable instanceof HrSeparation ? $document->documentable->user : null;

                return $owner !== null && app(HrAccess::class)->managesPerson($user, $owner);
            }

            // A candidate's CV: HR, and the hiring manager of one of their applications.
            if ($document->category === 'hr_candidate') {
                return $document->documentable instanceof HrCandidate
                    && app(HiringAccess::class)->canOpenCv($user, $document->documentable);
            }

            // A policy or handbook: HR, and everyone on staff the policy is addressed to.
            if ($document->category === 'hr_policy') {
                return $document->documentable instanceof HrPolicyVersion
                    && app(PolicyLibrary::class)->canOpen($user, $document->documentable);
            }

            // A course's slide deck: HR, and everyone on staff the published course is addressed to or given to.
            if ($document->category === 'hr_course_material') {
                return $document->documentable instanceof HrCourseStep
                    && app(Courses::class)->canOpenStep($user, $document->documentable);
            }

            if ($permission === null || ! $permissions->userCan($user, $permission)) {
                return false;
            }

            return true;
        });
    }

    private function configureRateLimiting(): void
    {
        RateLimiter::for('login', fn (Request $request): array => [
            Limit::perMinute(5)->by(Str::lower((string) $request->input('email')).'|'.$request->ip()),
            Limit::perMinute(30)->by($request->ip()),
        ]);

        RateLimiter::for('two-factor', fn (Request $request): Limit => Limit::perMinute(5)
            ->by('two-factor|'.($request->session()->get('auth.pending_user_id') ?? $request->ip())));

        RateLimiter::for('setup', fn (Request $request): Limit => Limit::perMinute(10)->by($request->ip()));

        // Password changes prove the current password or an administrator's session. The limit slows guessing.
        RateLimiter::for('password', fn (Request $request): Limit => Limit::perMinute(5)
            ->by('password|'.($request->user()?->id ?? $request->ip())));

        // Staff pages that load data as the person works (org chart, maps, integrations).
        RateLimiter::for('staff', fn (Request $request): Limit => Limit::perMinute(120)
            ->by('staff|'.($request->user()?->id ?? $request->ip())));

        // Pages anyone may open without signing in: the letter check, the demo entrance, the web app manifest.
        RateLimiter::for('public', fn (Request $request): Limit => Limit::perMinute(60)->by('public|'.$request->ip()));

        // Brand pictures are fetched by every page and mail program, often through one proxy: a wide ceiling.
        RateLimiter::for('public-assets', fn (Request $request): Limit => Limit::perMinute(600)->by('public-assets|'.$request->ip()));

        RateLimiter::for('downloads', fn (Request $request): Limit => Limit::perMinute(60)
            ->by((string) ($request->user()?->id ?? $request->ip())));

        // The HR API by address, so a token cannot be guessed; each client also has its own budget (AuthenticateHrApiClient).
        RateLimiter::for('hr-api-guard', fn (Request $request): Limit => Limit::perMinute(300)->by('hr-api-guard|'.$request->ip()));
        // Pairing with another install (App\Hr\Links\Links): a one-time invitation token is guessed at no faster than this.
        RateLimiter::for('hr-link-pair', fn (Request $request): Limit => Limit::perMinute(10)->by('hr-link-pair|'.$request->ip()));

        // Uploads from a signed-in person. A person never comes close; a script hammering it does.
        RateLimiter::for('uploads', fn (Request $request): Limit => Limit::perMinute(240)->by('uploads|'.($request->user()?->id ?? $request->ip())));
    }
}
