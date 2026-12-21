<?php

namespace App\Console\Commands;

use App\Edition\InstallChecks;
use App\Edition\ProvisionAnswers;
use App\Edition\Provisioning;
use App\Edition\ProvisionRefused;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * Sets up a new client's HR-edition install (App\Edition\Provisioning) after checking its environment
 * (App\Edition\InstallChecks). Safe to run again: a second run with the same answers changes nothing.
 */
class ProvisionHrInstall extends Command
{
    protected $signature = 'hr:provision
        {--answers= : A JSON answers file (its shape is shown below); options given as well win over it}
        {--brand-name= : The product name staff see, e.g. "Acme People"}
        {--short-name= : A shorter name for tight spaces}
        {--organisation= : The group\'s name on letters (default: the company name)}
        {--from-name= : The sender name on staff emails (default: the product name)}
        {--support-email= : Where staff write for help}
        {--website= : The group\'s website, e.g. acme.example}
        {--primary-colour= : #rrggbb}
        {--secondary-colour= : #rrggbb}
        {--accent-colour= : #rrggbb}
        {--sidebar-colour= : #rrggbb}
        {--company= : The first company\'s legal name}
        {--country= : Its two-letter country code, e.g. AE}
        {--city= : Its city}
        {--currency= : The three-letter currency its people are paid in (default USD)}
        {--timezone= : Its time zone, e.g. Asia/Dubai}
        {--working-week= : mon_fri, mon_sat or sun_thu (default mon_fri)}
        {--admin-name= : The first administrator\'s full name}
        {--admin-email= : The first administrator\'s work email}
        {--migrate : Run outstanding database migrations first}
        {--force-existing : Allow a database that already has people on staff; only what is missing is added}
        {--dry-run : Show what would be done and change nothing}';

    protected $help = <<<'HELP'
        Sets up a new client's install. Run it on the client's own server, with its own database. It first checks
        the environment (keys, database, mail sender, storage) and stops without changing anything when a check
        fails.

        It then creates, only where missing: the first administrator, with no password (a one-time setup link is
        printed on this console only: give it to them through a trusted channel), the brand, the first company and
        the standard grades. Run again with the same answers it changes nothing. It never deletes anything.

        Answers file (every key optional except where marked; currency defaults to USD, working_week to mon_fri):
          {
            "brand": {"name": "Acme People" (required), "short_name": "Acme", "organisation": "Acme Group",
                      "from_name": "Acme People", "support_email": "hr@acme.example", "website": "acme.example",
                      "colours": {"primary": "#0b6e4f", "secondary": "#08415c", "accent": "#f4a259", "sidebar": "#0b1d26"}},
            "company": {"name": "Acme Trading LLC" (required), "country": "AE" (required), "city": "Dubai",
                        "currency": "AED", "timezone": "Asia/Dubai" (required), "working_week": "mon_fri"},
            "admin": {"name": "Ada Admin" (required), "email": "ada@acme.example" (required)}
          }

        Examples:
          php artisan hr:provision --answers=storage/app/acme.json --dry-run
          php artisan hr:provision --answers=storage/app/acme.json --migrate
          php artisan hr:provision --brand-name="Acme People" --company="Acme Trading LLC" --country=AE \
              --currency=AED --timezone=Asia/Dubai --admin-name="Ada Admin" --admin-email=ada@acme.example
        HELP;

    protected $description = 'Set up a new install: check the environment, then create the first administrator (a one-time setup link, never a password), the brand, the first company and the standard grades. Safe to run again; never deletes anything.';

    public function handle(InstallChecks $checks, Provisioning $provisioning): int
    {
        $dryRun = (bool) $this->option('dry-run');

        try {
            $answers = ProvisionAnswers::from($this->option('answers'), $this->options());
        } catch (InvalidArgumentException $invalid) {
            $this->error('The answers are not complete or not valid. Nothing was changed.');
            foreach (explode("\n", $invalid->getMessage()) as $problem) {
                $this->line('  - '.$problem);
            }

            return self::FAILURE;
        }

        $this->info('Checking this install');
        $environment = $checks->environment();
        $this->printChecks($environment);

        $blocking = collect($environment)->filter(fn (array $check): bool => $check['status'] === InstallChecks::FAIL && ! ($check['key'] === 'migrations' && $this->option('migrate')));

        if ($blocking->isNotEmpty()) {
            $this->newLine();
            $this->error('Put the failed '.($blocking->count() === 1 ? 'check' : 'checks').' right, then run this again. Nothing was changed.');

            return self::FAILURE;
        }

        $pending = $checks->pendingMigrations();

        if ($pending !== []) {
            if ($dryRun) {
                $this->newLine();
                $this->line('Would run '.count($pending).' outstanding '.(count($pending) === 1 ? 'migration' : 'migrations').'.');
            } else {
                $this->newLine();
                $this->info('Running '.count($pending).' outstanding '.(count($pending) === 1 ? 'migration' : 'migrations'));
                $this->call('migrate', ['--force' => true]);
            }
        }

        $this->newLine();
        $this->info($dryRun ? 'What would be done (dry run: nothing is changed)' : 'Setting up');

        try {
            if ($dryRun) {
                $this->printSteps($provisioning->plan($answers, (bool) $this->option('force-existing')), true);

                return self::SUCCESS;
            }

            $result = $provisioning->apply($answers, (bool) $this->option('force-existing'));
        } catch (ProvisionRefused $refused) {
            $this->error($refused->getMessage());

            return self::FAILURE;
        } catch (QueryException $missingTables) {
            if (! $dryRun) {
                throw $missingTables;
            }

            $this->line('The rest of the plan can be shown once the migrations have run (run again with --migrate).');

            return self::SUCCESS;
        }

        $this->printSteps($result['steps'], false);

        if ($result['setup_url'] !== null) {
            $this->newLine();
            $this->warn('One-time setup link for '.$answers->get('admin.name').' <'.$answers->get('admin.email').'>');
            $this->line('Give it to them through a trusted channel. It expires in '.config('hr.auth.setup_link_hours').' hours and is not stored, mailed or shown again; it sets their password and authenticator. If it is lost: php artisan hr:user:setup-link '.$answers->get('admin.email'));
            $this->line($result['setup_url']);
        }

        $this->newLine();
        $this->line('Next: the administrator signs in and follows the setup guide ('.route('hr.setup.index').'). Check the install any time with php artisan hr:doctor.');

        return self::SUCCESS;
    }

    /** @param  list<array{key: string, label: string, status: string, detail: string}>  $checks */
    private function printChecks(array $checks): void
    {
        $this->table(['', 'Check', 'Result'], array_map(fn (array $check): array => [strtoupper($check['status']), $check['label'], $check['detail']], $checks));
    }

    /** @param  list<array{key: string, label: string, state: string, detail: string}>  $steps */
    private function printSteps(array $steps, bool $planned): void
    {
        $words = $planned
            ? [Provisioning::CREATE => 'will create', Provisioning::CHANGE => 'will change', Provisioning::KEEP => 'already there']
            : [Provisioning::CREATE => 'created', Provisioning::CHANGE => 'changed', Provisioning::KEEP => 'kept'];

        $this->table(['Step', 'Action', 'Detail'], array_map(fn (array $step): array => [$step['label'], $words[$step['state']], $step['detail']], $steps));

        if (! $planned && collect($steps)->every(fn (array $step): bool => $step['state'] === Provisioning::KEEP)) {
            $this->line('Everything was already in place. Nothing was changed.');
        }
    }
}
