<?php

namespace App\Mail;

use App\Auth\Role;
use App\Models\User;
use App\Notifications\SystemErrorAlert;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PDOException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Mails the active administrators when the application reports an error it could not handle. The same error (same
 * class, file and line) is mailed at most once per repeat window, and an alert that fails is never reported again,
 * so a broken mail server cannot cause a loop.
 */
final class SystemErrorAlerts
{
    private static bool $sending = false;

    public function send(Throwable $exception): void
    {
        if (self::$sending || ! config('hr.system_error_alerts.enabled') || $exception instanceof TransportExceptionInterface) {
            return;
        }

        self::$sending = true;

        try {
            $minutes = max(1, (int) config('hr.system_error_alerts.repeat_after_minutes', 60));

            if (! Cache::add('system-error-alert:'.$this->fingerprint($exception), true, now()->addMinutes($minutes))) {
                return;
            }

            $administrators = User::query()
                ->where('role', Role::Administrator->value)
                ->where('is_active', true)
                ->get()
                ->filter(fn (User $user): bool => filter_var($user->email, FILTER_VALIDATE_EMAIL) !== false);

            if ($administrators->isEmpty()) {
                return;
            }

            $alert = new SystemErrorAlert($this->describe($exception), $minutes);

            foreach ($administrators as $administrator) {
                $administrator->notify(clone $alert);
            }
        } catch (Throwable $failure) {
            // The original error is still logged by the handler; an alert that cannot be sent must not raise another.
            if ($failure instanceof TransportExceptionInterface) {
                app(MailSendLog::class)->failed($failure);
            }
        } finally {
            self::$sending = false;
        }
    }

    private function fingerprint(Throwable $exception): string
    {
        return sha1($exception::class.'|'.$exception->getFile().'|'.$exception->getLine());
    }

    /**
     * @return array{error: string, message: string, location: string, context: string, user: string, environment: string, occurred_at: string, url: string}
     */
    private function describe(Throwable $exception): array
    {
        $context = '';
        $url = url('/portal');

        if (app()->runningInConsole()) {
            $command = (string) ($_SERVER['argv'][1] ?? '');
            $context = $command !== '' ? 'Command: php artisan '.$command : 'Console';
        } else {
            $request = request();
            $context = $request->method().' /'.ltrim($request->path(), '/');

            if ($request->isMethod('GET')) {
                $url = $request->url();
            }
        }

        $user = '';

        try {
            $user = (string) (Auth::user()->name ?? '');
        } catch (Throwable) {
            // No session or guard while the error happened.
        }

        return [
            'error' => class_basename($exception),
            'message' => Str::limit(trim((string) preg_replace('/\s+/', ' ', $this->message($exception))), 300),
            'location' => Str::after($exception->getFile(), base_path().DIRECTORY_SEPARATOR).':'.$exception->getLine(),
            'context' => $context,
            'user' => $user,
            'environment' => (string) app()->environment(),
            'occurred_at' => now()->timezone(config('app.timezone'))->format('j M Y, H:i:s'),
            'url' => $url,
        ];
    }

    /**
     * What of the error's message may leave in a mail. A database error's message carries the SQL with its bound
     * values (names, addresses, amounts), so for one only the driver's own error is mailed, with its quoted values
     * removed; the query stays in the log.
     */
    private function message(Throwable $exception): string
    {
        if (! $exception instanceof QueryException && ! $exception instanceof PDOException) {
            return $exception->getMessage();
        }

        $cause = $exception instanceof QueryException ? $exception->getPrevious() : $exception;
        $detail = $cause !== null && ! $cause instanceof QueryException ? $cause->getMessage() : 'SQLSTATE['.$exception->getCode().']';

        return $exception::class.': '.preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", "'…'", $detail);
    }
}
