<?php

namespace App\Http\Controllers\Hr;

use App\Hr\HrAccess;
use App\Hr\Notices\HrNoticeMail;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Email notices: each person's own choice, and, for HR for the whole group, what is sent by email at all. */
class NoticeSettingsController extends Controller
{
    public function __construct(
        private readonly HrNoticeMail $mail,
        private readonly HrAccess $access,
    ) {}

    public function edit(Request $request): View
    {
        $user = $request->user();

        return view('hr.notices.edit', [
            'mode' => $this->mail->mode(),
            'modes' => HrNoticeMail::MODES,
            'wants' => $this->mail->personWants($user),
            'managesGroup' => $this->access->managesGroup($user),
            'address' => $user->email,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $input = $request->validate(['wants' => ['required', 'boolean']]);
        $this->mail->savePersonWants($request->user(), (bool) $input['wants']);

        return redirect()->route('hr.notices.edit')->with('hr_status', $input['wants'] ? 'HR notices will be emailed to you.' : 'HR notices will no longer be emailed to you. They still arrive in the bell.');
    }

    public function updateGroup(Request $request): RedirectResponse
    {
        $input = $request->validate(['mode' => ['required', Rule::in(array_keys(HrNoticeMail::MODES))]]);
        $this->mail->saveMode($input['mode'], $request->user());

        return redirect()->route('hr.notices.edit')->with('hr_status', 'Saved.');
    }

    public function test(Request $request): RedirectResponse
    {
        $this->mail->sendTest($request->user());

        return redirect()->route('hr.notices.edit')->with('hr_status', 'A test message is on its way to '.$request->user()->email.'. If it has not arrived in a few minutes, the mail server needs checking.');
    }
}
