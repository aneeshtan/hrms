<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A person of a subsidiary as its head office received them for the group directory: work details only, never an account here. Kept apart from this install's own records, under the link it came by (App\Hr\Links\LinkReceiver).
 */
class HrLinkPerson extends Model
{
    protected $table = 'hr_link_people';

    protected $guarded = ['id'];
}
