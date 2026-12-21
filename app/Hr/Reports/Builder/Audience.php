<?php

namespace App\Hr\Reports\Builder;

use App\Hr\Access\HrScopes;
use App\Hr\Access\Scope;
use App\Hr\LeaveDesk;
use App\Hr\Reports\Workforce;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * Whose rows a report shows, worked out for the person running it, every time it runs. HR and viewers read the people
 * of their part of the group (HrScopes::visible), exactly as the ready-made reports count them; a manager with no HR
 * access reads only the people who report to them. Pay columns are filled only for people in the runner's pay scope.
 *
 * Hiring datasets are for people who do HR work and read only the people they look after (HrScopes::managed).
 *
 * A saved report carries no scope of its own: whoever opens or receives it gets their own rows.
 */
final readonly class Audience
{
    public function __construct(
        public User $actor,
        public bool $readsHr,
        public bool $hasTeam,
        public Scope $scope,
        public Scope $managed,
        public Scope $payScope,
        public CarbonImmutable $today,
    ) {}

    public static function for(User $actor): self
    {
        $scopes = app(HrScopes::class);
        $visible = $scopes->visible($actor);

        return new self(
            $actor,
            ! $visible->isEmpty(),
            $actor->is_active && app(Workforce::class)->hasTeam($actor),
            $visible,
            $scopes->managed($actor),
            $scopes->pay($actor),
            LeaveDesk::today(),
        );
    }

    /** Whether this person may run reports at all. */
    public function canRun(): bool
    {
        return $this->actor->is_active && ($this->readsHr || $this->hasTeam);
    }

    /** Whether this person may see a column at all. */
    public function sees(Column $column): bool
    {
        return match ($column->audience) {
            Column::PAY => ! $this->payScope->isEmpty(),
            Column::HR => $this->readsHr,
            default => true,
        };
    }

    /** Whether the dataset is open to this person: some are for HR readers only. */
    public function opens(Dataset $dataset): bool
    {
        if ($dataset->hrWorkOnly()) {
            return $this->canRun() && ! $this->managed->isEmpty();
        }

        return $this->canRun() && ($this->readsHr || ! $dataset->hrOnly());
    }

    /**
     * Narrows a query to the rows this person may read: by the person each row is about, or by the company the record
     * carries.
     *
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public function constrain(Builder $query, Dataset $dataset): Builder
    {
        if (! $this->canRun()) {
            return $query->whereRaw('1 = 0');
        }

        if (! $this->opens($dataset)) {
            return $query->whereRaw('1 = 0');
        }

        if ($this->readsHr) {
            $scope = $dataset->hrWorkOnly() ? $this->managed : $this->scope;

            return $dataset->scopedByCompany()
                ? $scope->constrainByCompany($query, $dataset->companyExpression())
                : $scope->constrainByUser($query, $dataset->personExpression());
        }

        if ($dataset->hrOnly() || $dataset->scopedByCompany()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn($dataset->personExpression(), fn ($team) => $team
            ->select('id')
            ->from('users')
            ->where('reports_to_id', $this->actor->id)
            ->where('is_active', true));
    }

    /** Whether pay may be shown for a row about a person of this company. */
    public function seesPayFor(?int $companyId): bool
    {
        return $this->payScope->coversCompany($companyId);
    }
}
