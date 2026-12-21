<x-layouts.guest title="Sign in">
    <form method="POST" action="{{ route('login') }}" novalidate>
        @csrf
        <div class="hrc-form-group">
            <label class="hrc-label" for="email">Work email</label>
            <input id="email" name="email" type="email" class="hrc-input" value="{{ old('email') }}" autocomplete="username" placeholder="{{ app(\App\Branding\Branding::class)->emailPlaceholder() }}" required autofocus>
            @error('email')
                <p class="error" role="alert">{{ $message }}</p>
            @enderror
        </div>

        <div class="hrc-form-group">
            <label class="hrc-label" for="password">Password</label>
            <input id="password" name="password" type="password" class="hrc-input" autocomplete="current-password" placeholder="••••••••" required>
            @error('password')
                <p class="error" role="alert">{{ $message }}</p>
            @enderror
        </div>

        <button type="submit" class="hrc-btn-submit" data-busy-label="Signing in…">Sign in</button>
    </form>
    <p class="hint">Lost your password or authenticator? Ask an administrator.</p>
</x-layouts.guest>

