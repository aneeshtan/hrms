<?php

namespace App\Auth;

enum Role: string
{
    case Administrator = 'administrator';
    case QualityControl = 'quality_control';
    case HumanResources = 'human_resources';
    case MachineService = 'machine_service';
    // Self-service roles: a person who manages a team, and everyone else.
    case Manager = 'manager';
    case Employee = 'employee';

    public function label(): string
    {
        return match ($this) {
            self::Administrator => 'System Administrator',
            self::QualityControl => 'Quality Control (QC)',
            self::HumanResources => 'Human Resources (HR)',
            self::MachineService => 'Machine service',
            self::Manager => 'Manager',
            self::Employee => 'Employee',
        };
    }

    /** Plain-language reading of the permission matrix, shown before an administrator assigns a role. */
    public function accessSummary(): string
    {
        return match ($this) {
            self::Administrator => 'Full system access, including adding members, changing roles, member removal, integrations and settings.',
            self::QualityControl => 'The administrator\'s access to check everyone\'s work, but cannot change access: cannot add, edit or remove staff accounts, change anyone\'s role, or change roles and permissions.',
            self::HumanResources => 'Runs HR: employee files, leave, attendance, payroll, hiring and reports for the people they look after, and keeps reporting lines, departments and the holiday calendar.',
            self::MachineService => 'Machine account for integrations that post to this system.',
            self::Manager => 'Their own HR (leave, attendance, pay slips, documents) plus approvals and HR records for the people who report to them.',
            self::Employee => 'Their own HR only: leave, attendance, pay slips, documents, learning and requests.',
        };
    }

    /**
     * Roles a person can be given, grouped for role pickers.
     *
     * @return array<string, list<self>>
     */
    public static function assignableGroups(): array
    {
        return [
            'People & HR' => [self::HumanResources, self::Manager, self::Employee],
            'Administration' => [self::Administrator, self::QualityControl],
        ];
    }

    /**
     * The roles a role picker offers: four plain roles.
     *
     * @return list<self>
     */
    public static function offered(): array
    {
        return [self::Administrator, self::HumanResources, self::Manager, self::Employee];
    }

    /** Machine roles authenticate with API tokens and can never be given to a person. */
    public function isMachine(): bool
    {
        return $this === self::MachineService;
    }
}
