<?php

$literalAddressOrCidr = static function (string $value): bool {
    if ($value === '' || $value === '*') {
        return false;
    }

    if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
        return true;
    }

    if (preg_match('#\A(.+)/(\d{1,3})\z#', $value, $matches) !== 1) {
        return false;
    }

    $bits = (int) $matches[2];
    $address = $matches[1];

    if ($bits < 1) {
        return false;
    }

    if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
        return $bits <= 32;
    }

    return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false && $bits <= 128;
};

return [

    /*
    |--------------------------------------------------------------------------
    | Brand
    |--------------------------------------------------------------------------
    |
    | The brand (App\Branding\Branding) starts from the neutral values below;
    | an administrator's choices on /hr/branding (setting "brand") are laid
    | over it. Image paths are relative to public/ or full URLs. Colours are
    | #rrggbb.
    |
    */

    // Where this install's server and database are hosted, in the operator's own words (e.g. "AWS Frankfurt, eu-central-1").
    // The app cannot see it; the Security and data page shows this text, or "not stated" when it is empty.
    'hosting_region' => (string) env('HR_HOSTING_REGION', ''),

    'brand' => [
        'product_name' => (string) env('HR_BRAND_PRODUCT_NAME', 'HRMS'),
        'short_name' => (string) env('HR_BRAND_SHORT_NAME', 'HRMS'),
        // The word printed beside the logo in the sidebar and on the sign-in cover.
        'product_word' => (string) env('HR_BRAND_PRODUCT_WORD', ''),
        'description' => 'HRMS — people, leave, attendance, payroll inputs and HR records in one place.',
        'organisation_name' => (string) env('HR_BRAND_ORGANISATION', 'Example Company'),
        // Postal address, a line per entry, as letters print it.
        'organisation_address' => [],
        // The short address in the bar along the foot of the letterhead.
        'letterhead_address' => '',
        'website' => '',
        'website_url' => '',
        'support_email' => (string) env('HR_BRAND_SUPPORT_EMAIL', ''),
        // The staff notice sender (App\Mail\StaffActionMail). Outbound mail is allowed only from this address.
        'mail_from_address' => (string) env('HR_BRAND_MAIL_FROM_ADDRESS', 'noreply@example.com'),
        'mail_from_name' => (string) env('HR_BRAND_MAIL_FROM_NAME', 'HRMS'),
        'email_placeholder' => 'name@example.com',
        // The sign-in cover's line.
        'tagline' => 'Your people, in one place.',
        'tagline_detail' => 'Leave, attendance, documents and records for the whole team.',
        // White lockup for dark surfaces (sidebar, sign-in cover), the lockup for light surfaces, and the mark. Null
        // shows the product name instead.
        'logo_lockup' => null,
        'logo_lockup_on_light' => null,
        'logo_mark' => null,
        // Null draws a letter icon from the product name (components/favicon.blade.php).
        'favicon' => null,
        'app_icon' => null,
        'letterhead' => [
            'logo' => null,
            'mark' => null,
            'bar' => null,
            'watermark' => null,
        ],
        'colours' => [
            'primary' => '#4f46e5',
            'primary_dark' => '#4338ca',
            'secondary' => '#2563eb',
            'accent' => '#0d9488',
            'sidebar' => '#111827',
            'sidebar_active' => '#1f2937',
            'on_primary' => '#ffffff',
            'theme' => '#111827',
        ],
        'font_family' => 'Inter',
        // Dates printed on letters and documents.
        'timezone' => (string) env('HR_BRAND_TIMEZONE', 'Asia/Dubai'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Data vault
    |--------------------------------------------------------------------------
    |
    | Integration secrets, personal data and 2FA secrets are encrypted with
    | these keys, never with APP_KEY. Format:
    | "id:base64:KEY[,id:base64:KEY]". HR_DATA_KEY_ID selects the key used
    | for new values; older keys stay listed until hr:data-key:rotate ends.
    |
    */

    'data_keys' => (string) env('HR_DATA_KEYS', ''),

    'data_key_id' => (string) env('HR_DATA_KEY_ID', ''),

    // Database backups are encrypted with this key ("base64:KEY", from hr:backup-key:generate) before they leave the
    // server for the "backups" cloud disk. Without a copy kept off the server, the cloud backups cannot be restored.
    'backup_key' => (string) env('HR_BACKUP_KEY', ''),

    // Every column holding vault payloads, so hr:data-key:rotate leaves nothing on a retired key. A test compares
    // this list with the models' Vaulted casts. Non-vault values in a listed column (plain settings) are skipped.
    'vaulted_columns' => [
        'users' => ['two_factor_secret', 'two_factor_recovery_codes'],
        'settings' => ['value'],
        'employee_profiles' => ['personal_phone', 'emergency_contact', 'bank_name', 'bank_account', 'iban', 'labour_card_no'],
        'employee_pay' => ['basic', 'housing', 'transport', 'other'],
        'employee_documents' => ['number'],
        'hr_document_submissions' => ['number'],
        'hr_letters' => ['body'],
        'hr_requests' => ['details'],
        'hr_request_replies' => ['body'],
        'hr_survey_answers' => ['body'],
        'hr_suggestions' => ['body'],
        'hr_award_nominations' => ['reason'],
        'employee_movements' => ['pay_change'],
        'employee_custom_values' => ['value'],
        'employee_change_requests' => ['proposal'],
        'hr_separations' => ['reason', 'evidence_note', 'interview_summary'],
        'hr_settlements' => ['basic', 'gross', 'lines', 'total_earnings', 'total_deductions', 'net'],
        'hr_requisitions' => ['budget_monthly'],
        'hr_candidates' => ['phone'],
        'hr_interview_evaluations' => ['comments'],
        'hr_offers' => ['basic', 'housing', 'transport', 'other', 'letter_body'],
        'hr_referral_rewards' => ['amount'],
        'hr_appraisals' => ['goals_comment'],
        'hr_goals' => ['mid_self_note', 'mid_manager_note', 'self_comment', 'manager_comment'],
        'hr_appraisal_competencies' => ['self_comment', 'manager_comment'],
        'hr_calibration_steps' => ['reason'],
        'hr_pips' => ['objectives', 'support', 'outcome_note'],
        'hr_comp_review_lines' => ['current_pay', 'new_pay', 'increase_amount', 'manager_reason', 'hr_reason'],
        'employee_benefits' => ['amount'],
        'hr_bonus_lines' => ['base_amount', 'amount'],
        'hr_reward_letters' => ['body'],
        'hr_payroll_run_lines' => ['basic', 'housing', 'transport', 'other', 'gross', 'expenses', 'bonus', 'settlement', 'one_offs', 'working', 'note', 'calculation', 'net_pay'],
        'hr_provision_snapshots' => ['gratuity', 'leave'],
        'hr_attendance_explanations' => ['reason'],
        'hr_travel_requests' => ['advance_requested', 'advance_paid'],
        'hr_expense_claims' => ['trip_report', 'total', 'advance_deducted', 'payable'],
        'hr_expense_lines' => ['amount'],
        'hr_document_uploads' => ['number'],
        'hr_webhook_endpoints' => ['secret'],
        'hr_links' => ['secret', 'previous_secret'],
        'hr_link_outbox' => ['payload'],
        'hr_link_pay' => ['data'],
        'hr_link_transfers' => ['payload'],
        'hr_pay_structures' => ['lines'],
        'hr_loans' => ['amount', 'cash_settled'],
        'hr_loan_recoveries' => ['amount'],
        'hr_leave_encashments' => ['daily_rate', 'amount'],
    ],

    // Only literal proxy addresses. "*" would let any client spoof its IP and slip past rate limits.
    // Only literal proxy addresses. "*" would let any client spoof its IP and slip past rate limits.
    'trusted_proxies' => array_values(array_filter(
        array_map('trim', explode(',', (string) env('HR_TRUSTED_PROXIES', ''))),
        $literalAddressOrCidr,
    )),

    'auth' => [
        // Every staff account signs in with a password and an authenticator code. There is deliberately no switch.
        'setup_link_hours' => (int) env('HR_SETUP_LINK_HOURS', 72),
        'absolute_session_minutes' => (int) env('HR_ABSOLUTE_SESSION_MINUTES', 720),
        // A browser that passed the authenticator can skip it until this many days pass. The password is still required.
        // Office addresses renew that browser on each visit, up to the ceiling, which is one year from the first trust.
        // The address alone never skips the authenticator. "*" is ignored. Leave the list empty until the office public IP is known.
        'trusted_device_cookie' => 'hrms_device',
        'trusted_device_days' => (int) env('HR_TRUSTED_DEVICE_DAYS', 30),
        'office_trusted_device_days' => (int) env('HR_OFFICE_TRUSTED_DEVICE_DAYS', 90),
        'office_trust_ceiling_days' => (int) env('HR_OFFICE_TRUST_CEILING_DAYS', 365),
        'office_ips' => array_values(array_filter(
            array_map('trim', explode(',', (string) env('HR_OFFICE_IPS', ''))),
            $literalAddressOrCidr,
        )),
        'password_min_length' => 8,
        'check_breached_passwords' => (bool) env('HR_CHECK_BREACHED_PASSWORDS', true),
        'recovery_code_count' => 10,
        'two_factor_issuer' => (string) env('HR_TWO_FACTOR_ISSUER', 'HRMS'),
    ],

    'documents' => [
        'disk' => 'documents',
        'max_bytes' => (int) env('HR_DOCUMENT_MAX_BYTES', 10 * 1024 * 1024),
        // A virus scanner run on each upload before it is stored, e.g. "clamdscan --no-summary --fdpass". Exit
        // code 0 is clean, 1 infected; anything else refuses the upload. Empty: no scanner is installed.
        'malware_scan_command' => env('HR_MALWARE_SCAN_COMMAND', ''),
        'allowed_mime_types' => [
            'application/pdf' => 'pdf',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
        ],
        // Office and text files are accepted only where a category lists them: a CV arrives as Word or text as often
        // as PDF. They are always downloaded, never shown in the browser.
        'office_categories' => ['hr_candidate'],
        'office_mime_types' => [
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'application/msword' => 'doc',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
            'application/vnd.ms-excel' => 'xls',
            'application/rtf' => 'rtf',
            'text/rtf' => 'rtf',
            'text/plain' => 'txt',
            'text/csv' => 'csv',
        ],
        // A category without a permission cannot be stored or downloaded.
        'category_permissions' => [
            // The scan of a staff passport, visa or ID: HR, and the person it belongs to (view-document gate).
            'employee_document' => 'manage_hr',
            // A policy or handbook PDF: HR, and everyone on staff the policy is addressed to (view-document gate).
            'hr_policy' => 'manage_hr',
            // The supporting document of a leave request: the person, their manager and HR (view-document gate).
            'leave_attachment' => 'manage_hr',
            // The written evidence of a termination: HR only.
            'hr_separation' => 'manage_hr',
            // A candidate's CV: HR, and the hiring manager of one of their applications (view-document gate).
            'hr_candidate' => 'manage_hr',
            // A course's slide deck: HR, and everyone on staff the published course is addressed to or given to (view-document gate).
            'hr_course_material' => 'manage_hr',
            // A receipt on an expense claim: the person, their manager and HR (view-document gate).
            'hr_expense_receipt' => 'manage_hr',
        ],
    ],

    /*
    | How long the log of emails sent is kept before the nightly model prune removes it.
    */
    'retention' => [
        'mail_send_days' => (int) env('HR_RETAIN_MAIL_SEND_DAYS', 90),
    ],

    /*
    | Slow queries and slow pages are written to storage/logs/performance-{date}.log (App\Support\PerformanceLog), and
    | hr:performance:report sums them up, so speed work follows real use rather than guesses.
    */
    'performance' => [
        'enabled' => (bool) env('HR_PERFORMANCE_LOG', true),
        'slow_query_ms' => (float) env('HR_SLOW_QUERY_MS', 500),
        'slow_request_ms' => (int) env('HR_SLOW_REQUEST_MS', 2000),
    ],

    'attendance' => [
        // The day door attendance counts from until HR chooses one on Attendance; empty means not started.
        'counts_from' => env('HR_ATTENDANCE_COUNTS_FROM'),
    ],

    /*
    | Linked installs (App\Hr\Links\LinkUrls): http and private or loopback addresses, for two installs tried side by
    | side on one machine. Off unless set, and never honoured in production.
    */
    'links' => [
        'allow_local' => (bool) env('HR_LINKS_ALLOW_LOCAL', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | HRMS demo
    |--------------------------------------------------------------------------
    |
    | The product shown to prospective clients (App\Demo\HrmsDemo), under
    | /demo/HRMS, on its own sample database. `url` is the full public address
    | of the demo: every link the demo makes is pinned to it. With an access
    | code set, a visitor types it before choosing who to sign in as; empty
    | leaves the demo open to anyone who has the address. Off unless
    | HRMS_DEMO_ENABLED is set.
    |
    */
    'demo' => [
        'hrms' => [
            'enabled' => (bool) env('HRMS_DEMO_ENABLED', false),
            'url' => (string) env('HRMS_DEMO_URL', 'http://localhost/demo/HRMS'),
            'access_code' => (string) env('HRMS_DEMO_CODE', ''),
        ],
    ],

    /*
    | Staff notices raised by a page request are sent after the response, so the person who clicked does not wait for
    | the mail server. Off sends them before the page answers.
    */
    'staff_notices' => [
        'after_response' => (bool) env('HR_STAFF_NOTICES_AFTER_RESPONSE', true),
    ],

    'fx' => [
        // Download the UAE Central Bank's official rates on first use when the scheduled download is over six hours old.
        'central_bank_on_demand' => (bool) env('HR_FX_CENTRAL_BANK_ON_DEMAND', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | System error alerts
    |--------------------------------------------------------------------------
    |
    | Active administrators are mailed when the application reports an error
    | it could not handle, at most once an hour for the same error. Off in
    | the test suite unless a test turns it on.
    |
    */
    'system_error_alerts' => [
        'enabled' => (bool) env('HR_SYSTEM_ERROR_ALERTS', true),
        'repeat_after_minutes' => 60,
    ],
];
