<?php

namespace App\Http\Controllers\Hr;

use App\Hr\Guide\HrGuide;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;

class GuideController extends Controller
{
    public function __construct(private readonly HrGuide $guide) {}

    /** The guide to the People area, limited to the pages the person may open. */
    public function index(Request $request): View
    {
        return view('hr.guide.index', ['guide' => $this->guide->for($request->user())]);
    }
}
