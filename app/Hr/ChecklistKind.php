<?php

namespace App\Hr;

/** The two checklists HR runs for a person: joining and leaving. */
enum ChecklistKind: string
{
    case Onboarding = 'onboarding';
    case Offboarding = 'offboarding';

    public function label(): string
    {
        return $this === self::Onboarding ? 'Onboarding' : 'Exit';
    }
}
