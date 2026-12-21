{{-- Leave allowances and the onboarding and exit checklists: the settings HR used to keep on HR Centre. --}}
@php use App\Hr\LeaveDesk; @endphp
    <div class="card" id="allowances">
        <h2>Leave allowances</h2>
        @unless ($managesGroup)
            <p class="muted">These apply to the whole group, so only HR for the whole group changes them or carries leave forward. A person's own annual figure is on their employee file.</p>
            <p>Annual leave {{ LeaveDesk::days($allowances['annual']) }} a year · sick leave {{ LeaveDesk::days($allowances['sick']) }} a year @if ($policy['carry_max'] > 0) · up to {{ LeaveDesk::days($policy['carry_max']) }} carried into the next year @endif @if ($policy['accrual']) · earned month by month @endif</p>
        @else
        <form method="POST" action="{{ route('hr.allowances.update') }}">
            @csrf @method('PUT')
            <div class="fields">
                <div class="field"><label for="allow-annual">Annual leave, working days a year</label><input id="allow-annual" name="annual" type="number" min="0" max="99" step="0.5" value="{{ $allowances['annual'] }}" required></div>
                <div class="field"><label for="allow-sick">Sick leave, working days a year</label><input id="allow-sick" name="sick" type="number" min="0" max="99" step="0.5" value="{{ $allowances['sick'] }}" required></div>
            </div>
            <input type="hidden" name="policy" value="1">
            <div class="fields">
                <div class="field"><label for="allow-carry">Most unused annual days carried into the next year (0 = none)</label><input id="allow-carry" name="carry_max" type="number" min="0" max="99" step="0.5" value="{{ $policy['carry_max'] }}"></div>
            </div>
            <p><label><input type="checkbox" name="accrual" value="1" @checked($policy['accrual'])> Annual leave is earned month by month, and a joiner earns from the month they join</label></p>
            <button type="submit">Save allowances</button>
            <span class="meta">For everyone, unless a person's employee file gives a different annual figure. Public holidays are kept on KPIs → Calendar.</span>
        </form>
        @if ($policy['carry_max'] > 0)
            <form method="POST" action="{{ route('hr.leave.carry-forward') }}" data-confirm="Carry everyone's unused {{ $today->year - 1 }} annual leave into {{ $today->year }}, up to {{ LeaveDesk::days($policy['carry_max']) }} each?">
                @csrf
                <button type="submit">Carry forward unused {{ $today->year - 1 }} leave</button>
                <span class="meta">For everyone in the group, up to {{ LeaveDesk::days($policy['carry_max']) }} each, once per person. Each one appears in the person's file, where it can be removed.@if (app(LeaveDesk::class)->rules()['carry_needs_approval']) Carried days count only after they are approved below.@endif</span>
            </form>
        @endif
        @endunless
        @if (Route::has('hr.leave-import.index'))
            <p class="meta">Leave taken before {{ app(\App\Branding\Branding::class)->productName() }} kept it can be loaded from a CSV file on <a href="{{ route('hr.leave-import.index') }}">Import past leave</a>.</p>
        @endif
    </div>
    <div class="card" id="checklists">
        <h2>Onboarding and exit checklists</h2>
        <p class="muted">One step per line. A step belongs to HR unless the line starts with <code>Manager:</code> or <code>Employee:</code>; any step can be handed to someone else (IT, Finance) once a checklist is started.</p>
        @unless ($managesGroup)
            <p class="meta">The checklists are the same for the whole group, so only HR for the whole group changes them.</p>
        @endunless
        <form method="POST" action="{{ route('hr.checklists.templates') }}">
            @csrf @method('PUT')
            <div class="fields">
                <div class="field"><label for="tpl-on">Onboarding</label><textarea id="tpl-on" name="onboarding" rows="10" class="hrc-input" style="width:100%">{{ implode("\n", $templates['onboarding']) }}</textarea></div>
                <div class="field"><label for="tpl-off">Exit</label><textarea id="tpl-off" name="offboarding" rows="10" class="hrc-input" style="width:100%">{{ implode("\n", $templates['offboarding']) }}</textarea></div>
            </div>
            @if ($managesGroup)<button type="submit">Save checklists</button>@endif
        </form>
    </div>

