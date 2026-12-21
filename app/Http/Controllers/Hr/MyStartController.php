<?php

namespace App\Http\Controllers\Hr;

use App\Hr\LeaveDesk;
use App\Hr\Welcome\MyStart;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** "Getting started": the steps a person still owes their own record, one at a time. Everyone on staff has their own. */
class MyStartController extends Controller
{
    public function index(Request $request, MyStart $start): View
    {
        $person = $request->user();
        $steps = $start->steps($person);
        $asked = $request->query('step');

        return view('hr.welcome', [
            'steps' => $steps,
            'step' => is_string($asked) && $steps->has($asked) ? $steps[$asked] : $start->next($steps),
            'profile' => $person->employeeProfile,
            'required' => $start->requiredDocuments($person),
            'today' => LeaveDesk::today(),
        ]);
    }
}
