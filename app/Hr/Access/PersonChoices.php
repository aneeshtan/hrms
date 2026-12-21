<?php

namespace App\Hr\Access;

use App\Hr\HrAccess;
use App\Models\User;
use App\Team\Departments;
use Closure;

/**
 * Checks the people HR names on a form by id. A manager, buddy, interviewer or hiring manager may be any active
 * colleague: naming them gives only those everyday rights, which is HR's own call for their people. An HR partner
 * must be someone doing HR for the person, and a person picked from HR's own lists (someone being replaced) must be
 * one of the people the HR person looks after. HR for the whole group may name anyone.
 */
final class PersonChoices
{
    public function __construct(private readonly HrAccess $access) {}

    /** Whether the id is an active member of staff (never the system account) other than the given person. */
    public function isColleague(int $id, ?int $notPersonId = null): bool
    {
        return $id !== $notPersonId && Departments::staff(User::query())->whereKey($id)->exists();
    }

    /**
     * A validation rule: an active colleague other than the given person.
     *
     * @return Closure(string, mixed, Closure): void
     */
    public function colleague(?int $notPersonId = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($notPersonId): void {
            if (! is_numeric($value) || ! $this->isColleague((int) $value, $notPersonId)) {
                $fail('Choose an active colleague'.($notPersonId === null ? '.' : ' other than the person themselves.'));
            }
        };
    }

    /** Whether the person with this id is one the actor does HR for. HR for the whole group reaches everyone. */
    public function isManagedBy(User $actor, int $id): bool
    {
        return $this->access->managed($actor)->constrainUsers(User::query())->whereKey($id)->exists();
    }

    /**
     * Whether this colleague may be named someone's HR partner: anyone HR for the whole group picks, otherwise an
     * active member of staff who does HR for the company the person is (or is moving) in. The current partner is
     * always kept.
     */
    public function mayBeHrPartner(User $actor, User $person, int $partnerId, ?int $companyId): bool
    {
        if ($partnerId === $person->employeeProfile?->hr_partner_id) {
            return true;
        }

        if (! $this->isColleague($partnerId, $person->id)) {
            return false;
        }

        if ($this->access->managesGroup($actor)) {
            return true;
        }

        $partner = User::query()->find($partnerId);

        return $partner !== null && $this->access->managesCompany($partner, $companyId);
    }
}
