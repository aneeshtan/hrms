<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * The floor plan of one company or branch as it was last saved (App\Team\OfficeFloor, App\Hr\Office\SiteFloor).
 * Every text in it is plain; the page escapes all of it.
 *
 * @property int $id
 * @property int|null $company_id The company or branch the plan is for.
 * @property list<array<string, mixed>> $items Rooms, furniture and seats, each in the shape OfficeFloor::item() returns.
 * @property int $version Goes up by one with every saved change.
 * @property int|null $updated_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class OfficeLayout extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'items' => 'array',
            'version' => 'integer',
            'updated_by' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
