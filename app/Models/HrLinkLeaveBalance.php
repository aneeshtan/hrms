<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A person's leave balance of one kind and year at a subsidiary. Kept apart from this install's own records, under the link it came by (App\Hr\Links\LinkReceiver).
 */
class HrLinkLeaveBalance extends Model
{
    protected $table = 'hr_link_leave_balances';

    protected $guarded = ['id'];
}
