<?php

namespace App\Hr;

/** The identity and work documents HR keeps an expiry date for. */
enum DocumentKind: string
{
    case Passport = 'passport';
    case Visa = 'visa';
    case EmiratesId = 'emirates_id';
    case LabourCard = 'labour_card';
    case MedicalInsurance = 'medical_insurance';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Passport => 'Passport',
            self::Visa => 'Visa / work permit',
            self::EmiratesId => 'Emirates ID',
            self::LabourCard => 'Labour card',
            self::MedicalInsurance => 'Medical insurance',
            self::Other => 'Other document',
        };
    }
}
