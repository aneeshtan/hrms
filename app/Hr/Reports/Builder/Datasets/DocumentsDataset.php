<?php

namespace App\Hr\Reports\Builder\Datasets;

use App\Hr\DocumentKind;
use App\Hr\DocumentKinds;
use App\Hr\Reports\Builder\Audience;
use App\Hr\Reports\Builder\Column;
use App\Hr\Reports\Builder\Dataset;
use App\Hr\Reports\Builder\ReportDefinition;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** One row per staff document on file: its kind, expiry date and how soon it expires. Document numbers are never listed. */
final class DocumentsDataset extends Dataset
{
    public const EXPIRY = [
        'expired' => 'Expired',
        'within_30' => 'Expires within 30 days',
        'within_60' => 'Expires in 31 to 60 days',
        'within_90' => 'Expires in 61 to 90 days',
        'later' => 'Expires later',
        'no_expiry' => 'No expiry date',
    ];

    public function key(): string
    {
        return 'documents';
    }

    public function label(): string
    {
        return 'Documents and expiries';
    }

    public function description(): string
    {
        return 'One row per staff document: kind, expiry date and days left.';
    }

    public function columns(Audience $audience): array
    {
        $days = self::daysBetween(self::day($audience->today), 'doc.expires_on');

        return $this->personColumns() + self::keyed([
            new Column('document_kind', 'Document', Column::ENUM, 'doc.kind', options: self::kinds(), width: 20),
            new Column('expires_on', 'Expires on', Column::DATE, 'doc.expires_on', width: 12),
            new Column('days_to_expiry', 'Days to expiry', Column::NUMBER, '(case when doc.expires_on is null then null else '.$days.' end)', width: 10),
            new Column('expiry_status', 'Expiry', Column::ENUM, '(case when doc.expires_on is null then \'no_expiry\' when '.$days.' < 0 then \'expired\' when '.$days.' <= 30 then \'within_30\' when '.$days.' <= 60 then \'within_60\' when '.$days.' <= 90 then \'within_90\' else \'later\' end)', options: self::EXPIRY, width: 22),
            new Column('added_on', 'Added on', Column::DATE, 'date(doc.created_at)', width: 12),
        ]);
    }

    public function query(Audience $audience, ReportDefinition $definition): Builder
    {
        return $this->withPerson(DB::table('employee_documents as doc'), 'doc.user_id');
    }

    public function idExpression(): string
    {
        return 'doc.id';
    }

    public function defaultColumns(): array
    {
        return ['name', 'company', 'document_kind', 'expires_on', 'days_to_expiry', 'expiry_status'];
    }

    public function defaultSort(): ?string
    {
        return 'expires_on';
    }

    public function dateColumn(): ?string
    {
        return 'expires_on';
    }

    public function statusColumn(): ?string
    {
        return 'expiry_status';
    }

    /** @return array<string, string> */
    private static function kinds(): array
    {
        $kinds = [];

        foreach (DocumentKind::cases() as $kind) {
            $kinds[$kind->value] = $kind->label();
        }

        return app(DocumentKinds::class)->labels() + $kinds;
    }
}
