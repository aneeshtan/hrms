<x-layouts.guest title="Save your recovery codes">
    <p>Your account is ready. If you lose your phone, each of these codes signs you in once. They are shown only now.</p>
    <ul class="codes">
        @foreach ($recoveryCodes as $recoveryCode)
            <li>{{ $recoveryCode }}</li>
        @endforeach
    </ul>
    <p class="hint">Keep them in a password manager or on paper. Do not email them.</p>
    <p><a href="{{ route('login') }}">Continue to sign in</a></p>
</x-layouts.guest>
