<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A leave request of a person at a subsidiary: kind, dates, days and status, never the reason. Kept apart from this install's own records, under the link it came by (App\Hr\Links\LinkReceiver).
 */
class HrLinkLeave extends Model
{
    protected $table = 'hr_link_leave';

    protected $guarded = ['id'];
}
