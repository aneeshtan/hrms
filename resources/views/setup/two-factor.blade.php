<x-layouts.guest title="Connect your authenticator">
    <ol class="steps">
        <li>Open an authenticator app on your phone, such as Microsoft Authenticator or Google Authenticator.</li>
        <li>Scan this code, or type the key shown below it.</li>
    </ol>
    <img class="qr" src="{{ $qrCode }}" alt="QR code that adds {{ config('app.name') }} to an authenticator app" width="192" height="192">
    <p class="hint">Key: <code class="secret">{{ trim(chunk_split($secret, 4, ' ')) }}</code></p>

    <form method="POST" action="{{ route('setup.two-factor.confirm', ['token' => $token]) }}" novalidate>
        @csrf
        <label for="code">Enter the 6-digit code the app shows</label>
        <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required autofocus>
        @error('code')
            <p class="error" role="alert">{{ $message }}</p>
        @enderror

        <button type="submit">Finish setup</button>
    </form>
</x-layouts.guest>
