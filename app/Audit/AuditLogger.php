<?php

namespace App\Audit;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Writes append-only audit entries. Secret-looking fields are redacted before storage.
 */
final class AuditLogger
{
    private const REDACTED = '[redacted]';

    private const SENSITIVE_KEY = '/password|passwd|_pass$|^pass$|secret|token|api_?key|credential|recovery_code|^otp$|private_key/i';

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @param  array<string, mixed>  $context
     * @param  bool  $withoutClient  Leave out the request's IP address and user agent: for an entry about someone outside
     *                               the company (a customer rating through a public page) whose IP is not kept.
     */
    public function record(
        string $action,
        ?User $actor = null,
        ?string $entityType = null,
        int|string|null $entityId = null,
        ?array $before = null,
        ?array $after = null,
        array $context = [],
        bool $withoutClient = false,
    ): AuditLog {
        $request = ! $withoutClient && app()->bound('request') ? app('request') : null;

        // An administrator previewing the portal as a colleague acts under their own name: the entry names the
        // administrator, and says whose view they were in, so nothing done in a preview can be laid on the colleague.
        if ($actor !== null && ($actor->isPreview ?? false) && ($actor->realUser ?? null) instanceof User) {
            $context['acting_as_user_id'] = $actor->id;
            $actor = $actor->realUser;
        }

        return AuditLog::create([
            'user_id' => $actor?->id,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId === null ? null : (string) $entityId,
            'before' => $this->redact($before),
            'after' => $this->redact($after),
            'context' => $context === [] ? null : $this->redact($context),
            'ip_address' => $request instanceof Request ? $request->ip() : null,
            'user_agent' => $request instanceof Request && $request->userAgent() !== null
                ? Str::limit($request->userAgent(), 255, '')
                : null,
        ]);
    }

    /**
     * Replaces secret-looking fields at any depth, so imported history is stored the same way as new entries.
     *
     * @param  array<string, mixed>|null  $data
     * @return array<string, mixed>|null
     */
    public function redact(?array $data): ?array
    {
        if ($data === null) {
            return null;
        }

        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY, $key) === 1) {
                $data[$key] = self::REDACTED;
            } elseif (is_array($value)) {
                $data[$key] = $this->redact($value);
            }
        }

        return $data;
    }
}
