<?php

namespace App\Hr\Reports\Builder\Datasets;

use App\Hr\Reports\Builder\Audience;
use App\Hr\Reports\Builder\Column;
use App\Hr\Reports\Builder\Dataset;
use App\Hr\Reports\Builder\ReportDefinition;
use App\Models\HrTravelBand;
use App\Models\HrTravelRequest;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** One row per business trip asked for: purpose, destination, dates, class and where it stands. No advance amounts. */
final class TravelDataset extends Dataset
{
    public function key(): string
    {
        return 'travel';
    }

    public function label(): string
    {
        return 'Travel requests';
    }

    public function description(): string
    {
        return 'One row per business trip: purpose, destination, dates, class and status.';
    }

    public function columns(Audience $audience): array
    {
        return $this->personColumns() + self::keyed([
            new Column('purpose', 'Purpose', Column::TEXT, 'tr.purpose', width: 36),
            new Column('city', 'City', Column::TEXT, 'tr.city', width: 16),
            new Column('destination_country', 'Destination country', Column::TEXT, 'tr.country', width: 9),
            new Column('international', 'International', Column::BOOL, 'tr.is_international', width: 9),
            new Column('starts_on', 'Leaves on', Column::DATE, 'tr.starts_on', width: 12),
            new Column('ends_on', 'Back on', Column::DATE, 'tr.ends_on', width: 12),
            new Column('hotel_nights', 'Hotel nights', Column::NUMBER, 'tr.hotel_nights', width: 9),
            new Column('travel_class', 'Class', Column::ENUM, 'tr.travel_class', options: HrTravelBand::CLASSES, width: 12),
            new Column('urgent', 'Urgent', Column::BOOL, 'tr.is_urgent', width: 8),
            new Column('travel_status', 'Status', Column::ENUM, 'tr.status', options: HrTravelRequest::STATUSES, width: 22),
            new Column('submitted_on', 'Sent on', Column::DATE, 'date(tr.submitted_at)', width: 12),
        ]);
    }

    public function query(Audience $audience, ReportDefinition $definition): Builder
    {
        return $this->withPerson(DB::table('hr_travel_requests as tr'), 'tr.user_id');
    }

    public function idExpression(): string
    {
        return 'tr.id';
    }

    public function defaultColumns(): array
    {
        return ['name', 'company', 'purpose', 'city', 'starts_on', 'ends_on', 'travel_status'];
    }

    public function dateColumn(): ?string
    {
        return 'starts_on';
    }

    public function statusColumn(): ?string
    {
        return 'travel_status';
    }
}
