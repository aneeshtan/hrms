{{-- The top of every Payroll page: the People links, the Payroll links and any message. Expects $heading and $intro. --}}
@include('hr.partials.nav')
<h1>{{ $heading }}</h1>
<p class="muted">{{ $intro }}</p>
<nav class="row" aria-label="Payroll pages" style="gap:6px;flex-wrap:wrap;margin-bottom:12px">
    @foreach (['hr.payroll.index' => 'Monthly runs and budgets', 'hr.payroll.components' => 'Pay components', 'hr.payroll.loans' => 'Loans and advances', 'hr.payroll.provisions' => 'Provisions', 'hr.payroll.finance' => 'Finance hand-off'] as $payrollRoute => $payrollLabel)
        <a href="{{ route($payrollRoute) }}" class="pill {{ request()->routeIs($payrollRoute) ? 'pill-blue' : 'pill-gray' }}" @if (request()->routeIs($payrollRoute)) aria-current="page" @endif>{{ $payrollLabel }}</a>
    @endforeach
</nav>

@if (session('hr_status'))
    <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
@endif
@if (session('hr_error'))
    <ul class="errors" role="alert"><li>{{ session('hr_error') }}</li></ul>
@endif
