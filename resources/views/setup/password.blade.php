<x-layouts.guest title="Set up your account">
    <p>Hello {{ $user->name }}. Choose a password for <strong>{{ $user->email }}</strong>. Next you will connect an authenticator app.</p>
    <form method="POST" action="{{ route('setup.password', ['token' => $token]) }}" novalidate>
        @csrf
        <label for="password">Choose a password</label>
        <input id="password" name="password" type="password" autocomplete="new-password" minlength="{{ config('hr.auth.password_min_length') }}" required autofocus>
        <p class="hint">At least {{ config('hr.auth.password_min_length') }} characters.</p>
        @error('password')
            <p class="error" role="alert">{{ $message }}</p>
        @enderror

        <label for="password_confirmation">Type it again</label>
        <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required>

        <button type="submit">Continue</button>
    </form>
</x-layouts.guest>
