<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A subsidiary company's headcount and movement figures for one month, as its head office received them. Kept apart from this install's own records, under the link it came by (App\Hr\Links\LinkReceiver).
 */
class HrLinkFigure extends Model
{
    protected $table = 'hr_link_figures';

    protected $guarded = ['id'];
}
