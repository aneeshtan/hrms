# HRMS

A self-hosted HR system on Laravel: employee files, leave, attendance and shifts, payroll inputs, hiring and
onboarding, performance, rewards, learning, travel and expenses, helpdesk, policies, letters, reports, an HR API and
webhooks, and linked installs for a group of companies.

## Install

Requirements: PHP 8.3+, Composer, a MySQL/MariaDB or SQLite database, and Node.js only if you rebuild the world map
script.

```sh
composer install
cp .env.example .env
php artisan key:generate
php artisan hr:data-key:generate key1   # paste the printed entry into HR_DATA_KEYS and set HR_DATA_KEY_ID=key1
php artisan hr:backup-key:generate      # paste into HR_BACKUP_KEY
php artisan migrate --force
php artisan hr:provision                # first administrator (one-time setup link), brand, first company, grades
```

Run the scheduler (`php artisan schedule:work`, or `schedule:run` from cron every minute) and a queue worker
(`php artisan queue:work`). `php artisan hr:doctor` checks an install without changing anything.

## Environment keys

All keys are listed with comments in `.env.example`. The ones that matter first:

| Key | Purpose |
| --- | --- |
| `APP_URL` | The address staff use. |
| `HR_DATA_KEYS`, `HR_DATA_KEY_ID` | Keys of the data vault that encrypts personal data and secrets. Keep a copy off the server. |
| `HR_BACKUP_KEY`, `BACKUP_CLOUD_*` | Encryption key and S3-compatible bucket for off-site database backups. |
| `HR_BRAND_*` | Brand defaults; administrators change them on `/hr/branding`. |
| `HR_PUBLIC_URL` | Optional separate address for the public letter check page. |
| `HR_OFFICE_IPS`, `HR_TRUSTED_PROXIES` | Office addresses (longer trusted-browser renewal) and proxies in front of the app. |
| `HR_MALWARE_SCAN_COMMAND` | Optional virus scanner run on every upload. |
| `HRMS_DEMO_*` | The sample-data demo under `/demo/HRMS`. |

## Commands

| Command | What it does |
| --- | --- |
| `hr:provision` | Set up a new install: first administrator, brand, first company, standard grades. Safe to re-run. |
| `hr:doctor` | Check keys, database, queue, mail, backups, HTTPS, two-factor and storage. |
| `hr:user:create`, `hr:user:setup-link`, `hr:user:setup-links`, `hr:user:deactivate` | Staff accounts and one-time setup links. |
| `hr:data-key:generate`, `hr:data-key:rotate` | Data vault keys. |
| `hr:backup-key:generate`, `hr:backup-database`, `hr:backup-database:decrypt` | Encrypted database backups. |
| `hr:demo:build` | Build the demo's own sample database. |
| other `hr:*` | The scheduled HR jobs (alerts, approvals, attendance digest, exits, learning, policies, reports, surveys, links). See `php artisan schedule:list`. |

## Tests

```sh
vendor/bin/phpunit
```
