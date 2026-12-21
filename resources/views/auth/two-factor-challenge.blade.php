<x-layouts.guest title="Two-factor check" subtitle="Enter your 6-digit security code from your authenticator app">
    <form method="POST" action="{{ route('two-factor.challenge') }}" novalidate>
        @csrf
        <div class="hrc-form-group">
            <label class="hrc-label" for="code">6-digit code from your authenticator app</label>
            <input id="code" name="code" type="text" class="hrc-input" inputmode="numeric" autocomplete="one-time-code" maxlength="7" autofocus style="text-align:center; font-size:20px; letter-spacing:4px; font-weight:700;">
            @error('code')
                <p class="error" role="alert">{{ $message }}</p>
            @enderror
        </div>

        <details @if ($errors->has('recovery_code')) open @endif style="margin: 16px 0;">
            <summary style="font-size:12.5px; color:var(--teal); cursor:pointer; font-weight:600;">Use an emergency recovery code instead</summary>
            <div class="hrc-form-group" style="margin-top: 12px;">
                <label class="hrc-label" for="recovery_code">Recovery code</label>
                <input id="recovery_code" name="recovery_code" type="text" class="hrc-input" autocomplete="off" maxlength="40" placeholder="XXXXX-XXXXX">
                @error('recovery_code')
                    <p class="error" role="alert">{{ $message }}</p>
                @enderror
            </div>
        </details>

        <div class="hrc-form-group">
            <label class="hrc-label" for="trust_device">
                <input id="trust_device" name="trust_device" type="checkbox" value="1" @checked(! $errors->any() || old('trust_device'))>
                Trust this browser
            </label>
            <p class="hint" style="margin-top: 8px;">The password is required every sign-in. This browser skips the authenticator for {{ $trustDays }} days. @if ($onOfficeNetwork) This office network renews that on each visit, up to a year after this browser was first trusted. @else From an office address an administrator has listed, each visit renews that, up to a year after this browser was first trusted. @endif An emergency recovery code forgets every trusted browser.</p>
            @error('trust_device')
                <p class="error" role="alert">{{ $message }}</p>
            @enderror
        </div>

        <button type="submit" class="hrc-btn-submit">Verify &amp; Enter Portal</button>
    </form>
</x-layouts.guest>

