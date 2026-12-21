<?php

namespace App\Hr\LeaveRules;

use App\Hr\LeaveType;
use App\Models\HrLeaveType;

/**
 * The rules of one kind of leave as they apply to one person: either a built-in kind as it has always worked, or what
 * HR entered for the person's country or company.
 */
final readonly class LeaveRule
{
    public const COMPANY = 'company';

    public const COUNTRY = 'country';

    public const EVERYONE = 'everyone';

    /**
     * @param  string|null  $appliesTo  Where the row HR entered applies (COMPANY, COUNTRY or EVERYONE); null for a built-in kind with nothing entered.
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $counting = 'inherit',
        public ?float $allowance = null,
        public string $paid = 'full',
        public bool $needsBalance = false,
        public ?string $gender = null,
        public ?int $minServiceMonths = null,
        public ?float $maxDays = null,
        public bool $needsAttachment = false,
        public ?float $attachmentOverDays = null,
        public bool $halfDayAllowed = true,
        public bool $builtIn = false,
        public ?string $appliesTo = null,
        public bool $encashable = false,
        public ?float $encashMaxDays = null,
    ) {}

    /** A built-in kind with nothing entered for it: no limits, and a balance only where a yearly allowance is kept. */
    public static function builtIn(LeaveType $type): self
    {
        return new self(
            key: $type->value,
            label: $type->label(),
            paid: $type === LeaveType::Unpaid ? 'unpaid' : 'full',
            needsBalance: $type->hasAllowance(),
            builtIn: true,
        );
    }

    public static function fromRow(HrLeaveType $row): self
    {
        return new self(
            key: $row->key,
            label: $row->label,
            counting: $row->counting,
            allowance: $row->allowance_days,
            paid: $row->paid,
            needsBalance: $row->needs_balance,
            gender: $row->gender,
            minServiceMonths: $row->min_service_months,
            maxDays: $row->max_days,
            needsAttachment: $row->needs_attachment,
            attachmentOverDays: $row->attachment_over_days,
            halfDayAllowed: $row->half_day_allowed,
            builtIn: LeaveType::tryFrom($row->key) !== null,
            appliesTo: $row->company_id !== null ? self::COMPANY : ($row->country !== null ? self::COUNTRY : self::EVERYONE),
            encashable: (bool) $row->encashable,
            encashMaxDays: $row->encash_max_days,
        );
    }

    /** Whether HR entered this for the person's company or country, rather than for everyone or not at all. */
    public function isLocal(): bool
    {
        return in_array($this->appliesTo, [self::COMPANY, self::COUNTRY], true);
    }

    public function isCompOff(): bool
    {
        return $this->key === LeaveType::CompOff->value;
    }

    /** Whether a request of this many days must come with a supporting document. */
    public function attachmentNeededFor(float $days): bool
    {
        return $this->needsAttachment && $days > (float) ($this->attachmentOverDays ?? 0);
    }
}
