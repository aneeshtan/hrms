<?php

namespace App\Hr;

/** The letters a person can ask HR for. */
enum LetterType: string
{
    case SalaryCertificate = 'salary_certificate';
    case Employment = 'employment';
    case Experience = 'experience';
    case Noc = 'noc';

    public function label(): string
    {
        return match ($this) {
            self::SalaryCertificate => 'Salary certificate',
            self::Employment => 'Employment letter',
            self::Experience => 'Experience letter',
            self::Noc => 'No objection certificate (NOC)',
        };
    }

    /** The heading printed on the letter. */
    public function heading(): string
    {
        return match ($this) {
            self::SalaryCertificate => 'Salary Certificate',
            self::Employment => 'Employment Certificate',
            self::Experience => 'Experience Certificate',
            self::Noc => 'No Objection Certificate',
        };
    }
}
