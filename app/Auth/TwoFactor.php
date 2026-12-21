<?php

namespace App\Auth;

use App\Branding\Branding;
use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * Authenticator-app codes and single-use recovery codes.
 *
 * Each accepted authenticator code records its 30-second time step, and codes from that step or earlier are refused,
 * so an intercepted code cannot be replayed.
 */
class TwoFactor
{
    private const WINDOW = 1;

    public function __construct(private readonly Google2FA $google2fa) {}

    public function generateSecret(): string
    {
        return $this->google2fa->generateSecretKey(32);
    }

    public function qrCodeDataUri(string $email, string $secret): string
    {
        $otpauthUrl = $this->google2fa->getQRCodeUrl(app(Branding::class)->twoFactorIssuer(), $email, $secret);
        $svg = (new Writer(new ImageRenderer(new RendererStyle(192, 1), new SvgImageBackEnd)))->writeString($otpauthUrl);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /**
     * The time step a code belongs to, or null when the code is not valid after the given step.
     */
    public function acceptedTimestep(string $secret, string $code, int $lastTimestep = 0): ?int
    {
        $digits = preg_replace('/\s+/', '', $code) ?? '';

        if (preg_match('/^\d{6}$/D', $digits) !== 1) {
            return null;
        }

        $timestep = $this->google2fa->verifyKeyNewer($secret, $digits, $lastTimestep, self::WINDOW);

        return is_int($timestep) ? $timestep : null;
    }

    /**
     * Accepts a code for a saved authenticator. The time step is claimed with a conditional update,
     * so two simultaneous requests cannot both succeed with one code.
     */
    public function verify(User $user, string $code): bool
    {
        $secret = $user->two_factor_secret;

        if ($secret === null) {
            return false;
        }

        $timestep = $this->acceptedTimestep($secret, $code, (int) $user->two_factor_last_timestep);

        if ($timestep === null) {
            return false;
        }

        return User::query()
            ->whereKey($user->id)
            ->where(fn ($query) => $query->whereNull('two_factor_last_timestep')->orWhere('two_factor_last_timestep', '<', $timestep))
            ->update(['two_factor_last_timestep' => $timestep]) === 1;
    }

    /**
     * @return list<string>
     */
    public function generateRecoveryCodes(): array
    {
        return array_map(
            fn (): string => Str::lower(Str::random(5).'-'.Str::random(5)),
            range(1, (int) config('hr.auth.recovery_code_count')),
        );
    }

    /**
     * @param  list<string>  $codes
     * @return list<string>
     */
    public function hashRecoveryCodes(array $codes): array
    {
        return array_map(fn (string $code): string => hash('sha256', $code), $codes);
    }

    public function useRecoveryCode(User $user, string $code): bool
    {
        $hash = hash('sha256', Str::lower(preg_replace('/\s+/', '', $code) ?? ''));

        return DB::transaction(function () use ($user, $hash): bool {
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->first();
            $remaining = $lockedUser?->two_factor_recovery_codes ?? [];

            foreach ($remaining as $index => $storedHash) {
                if (hash_equals($storedHash, $hash)) {
                    unset($remaining[$index]);
                    $lockedUser->forceFill(['two_factor_recovery_codes' => array_values($remaining)])->save();

                    return true;
                }
            }

            return false;
        });
    }

    public function remainingRecoveryCodes(User $user): int
    {
        return count(User::query()->find($user->id)?->two_factor_recovery_codes ?? []);
    }
}
