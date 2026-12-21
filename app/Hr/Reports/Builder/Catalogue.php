<?php

namespace App\Hr\Reports\Builder;

use App\Hr\Reports\Builder\Datasets\AttendanceDaysDataset;
use App\Hr\Reports\Builder\Datasets\CandidatesDataset;
use App\Hr\Reports\Builder\Datasets\DocumentsDataset;
use App\Hr\Reports\Builder\Datasets\ExpenseClaimsDataset;
use App\Hr\Reports\Builder\Datasets\JoinersLeaversDataset;
use App\Hr\Reports\Builder\Datasets\LearningDataset;
use App\Hr\Reports\Builder\Datasets\LeaveBalancesDataset;
use App\Hr\Reports\Builder\Datasets\LeaveRequestsDataset;
use App\Hr\Reports\Builder\Datasets\MovementsDataset;
use App\Hr\Reports\Builder\Datasets\PeopleDataset;
use App\Hr\Reports\Builder\Datasets\RequisitionsDataset;
use App\Hr\Reports\Builder\Datasets\TravelDataset;

/**
 * Every dataset a report can be built on. Only these classes, and only the columns each one lists, can ever reach a
 * query: a key a request names that is not here is refused.
 */
final class Catalogue
{
    /** @var list<class-string<Dataset>> */
    private const DATASETS = [
        PeopleDataset::class,
        LeaveRequestsDataset::class,
        LeaveBalancesDataset::class,
        AttendanceDaysDataset::class,
        MovementsDataset::class,
        JoinersLeaversDataset::class,
        DocumentsDataset::class,
        TravelDataset::class,
        ExpenseClaimsDataset::class,
        RequisitionsDataset::class,
        CandidatesDataset::class,
        LearningDataset::class,
    ];

    /** @var array<string, Dataset>|null */
    private ?array $datasets = null;

    /** @return array<string, Dataset> */
    public function all(): array
    {
        if ($this->datasets === null) {
            $this->datasets = [];

            foreach (self::DATASETS as $class) {
                $dataset = new $class;
                $this->datasets[$dataset->key()] = $dataset;
            }
        }

        return $this->datasets;
    }

    public function find(string $key): ?Dataset
    {
        return $this->all()[$key] ?? null;
    }

    /**
     * The datasets this person may build a report on.
     *
     * @return array<string, Dataset>
     */
    public function for(Audience $audience): array
    {
        return array_filter($this->all(), fn (Dataset $dataset): bool => $audience->opens($dataset));
    }

    /**
     * The columns of a dataset this person may see.
     *
     * @return array<string, Column>
     */
    public function columnsFor(Dataset $dataset, Audience $audience): array
    {
        return array_filter($dataset->columns($audience), fn (Column $column): bool => $audience->sees($column));
    }
}
