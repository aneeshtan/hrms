<?php

namespace App\Http\Controllers\Demo;

use App\Auth\StaffSignIn;
use App\Demo\HrmsDemo;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The front door of the HRMS demo: a visitor chooses who to sign in as (a group HR director, a country HR manager, a
 * line manager, an employee and so on) and is signed in as that sample person, with no password. It exists only inside
 * the demo (HrmsDemoGate), whose database holds sample people only.
 */
class HrmsDemoController extends Controller
{
    public function enter(Request $request): View
    {
        return view('demo.hrms-enter', [
            'personas' => HrmsDemo::PERSONAS,
            'needsCode' => $this->needsCode($request),
            'current' => HrmsDemo::personaOf($request->user()),
        ]);
    }

    public function signIn(Request $request, StaffSignIn $signIn): RedirectResponse
    {
        $code = (string) config('hr.demo.hrms.access_code');

        if ($this->needsCode($request)) {
            if (! hash_equals($code, (string) $request->input('code'))) {
                return back()->withErrors(['code' => 'That access code is not right. Check it with the person who sent you the link.']);
            }

            $request->session()->put('demo.hrms.code_ok', true);
        }

        $input = $request->validate(['persona' => ['required', Rule::in(array_keys(HrmsDemo::PERSONAS))]]);
        $person = HrmsDemo::persona($input['persona']);

        if ($person === null) {
            return back()->withErrors(['persona' => 'That sample person is missing. Ask for the demo to be rebuilt.']);
        }

        if ($request->user() !== null) {
            Auth::logout();
        }

        $request->session()->forget('url.intended');

        return $signIn->establish($request, $person, 'demo', ['persona' => $input['persona']]);
    }

    private function needsCode(Request $request): bool
    {
        return (string) config('hr.demo.hrms.access_code') !== '' && ! $request->session()->get('demo.hrms.code_ok', false);
    }
}
