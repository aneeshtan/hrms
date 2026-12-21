<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An organisation unit of a subsidiary (country, company or branch, department) as its head office received it. Kept apart from this install's own records, under the link it came by (App\Hr\Links\LinkReceiver).
 */
class HrLinkOrgUnit extends Model
{
    protected $table = 'hr_link_org_units';

    protected $guarded = ['id'];
}
