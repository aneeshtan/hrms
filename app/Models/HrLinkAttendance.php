<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A person's attendance on one day at a subsidiary: status and hours, never where they were. Kept apart from this install's own records, under the link it came by (App\Hr\Links\LinkReceiver).
 */
class HrLinkAttendance extends Model
{
    protected $table = 'hr_link_attendance';

    protected $guarded = ['id'];
}
