{{-- Email notices (App\Hr\Notices\HrNoticeMail): the person's own choice, and for HR for the whole group what is
     emailed at all. Every notice still lands in the bell. --}}
<x-layouts.app title="Email notices">
    @include('hr.partials.nav')

    <div class="hr-head">
        <div>
            <h1>Email notices</h1>
            <p class="muted">Every HR notice arrives in the bell at the top of the page. It can also be sent to your email, with a button to the page where you act.</p>
        </div>
    </div>

    @if (session('hr_status'))
        <p class="hrc-settings-status" role="status">{{ session('hr_status') }}</p>
    @endif

    <div class="card">
        <h2>Your emails</h2>
        @if ($mode === \App\Hr\Notices\HrNoticeMail::OFF)
            <p class="muted">HR has not turned email notices on, so nothing is emailed yet. Your choice below applies once they are on.</p>
        @else
            <p class="muted">Sent to <strong>{{ $address }}</strong>: {{ lcfirst($modes[$mode]) }}.</p>
        @endif
        <form method="POST" action="{{ route('hr.notices.update') }}">
            @csrf
            @method('PUT')
            <div class="field">
                <label><input type="radio" name="wants" value="1" @checked($wants)> Email me HR notices</label>
                <label><input type="radio" name="wants" value="0" @checked(! $wants)> The bell only, no email</label>
            </div>
            <button type="submit" class="primary">Save my choice</button>
        </form>
    </div>

    @if ($managesGroup)
        <div class="card">
            <h2>What is sent by email</h2>
            <p class="muted">For everyone in the group. Each person can still turn their own emails off.</p>
            <form method="POST" action="{{ route('hr.notices.group') }}">
                @csrf
                @method('PUT')
                <div class="field">
                    @foreach ($modes as $value => $label)
                        <label><input type="radio" name="mode" value="{{ $value }}" @checked($mode === $value)> {{ $label }}</label>
                    @endforeach
                </div>
                <button type="submit" class="primary">Save</button>
            </form>

            <h3>Check that email works</h3>
            <p class="muted">Sends one message to your own address, {{ $address }}, whatever is chosen above.</p>
            <form method="POST" action="{{ route('hr.notices.test') }}">
                @csrf
                <button type="submit">Send me a test</button>
            </form>
        </div>
    @endif
</x-layouts.app>
