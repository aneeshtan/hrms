<?php

namespace App\Hr\Integrations;

use Illuminate\Http\JsonResponse;

/**
 * The one error body of the HR API: {"error": {"code": "...", "message": "...", "fields": {...}}}. The code is fixed
 * per status so a client can act on it; the message is for a person.
 */
final class ApiErrors
{
    public const CODES = [
        400 => 'bad_request',
        401 => 'unauthorized',
        403 => 'forbidden',
        404 => 'not_found',
        405 => 'method_not_allowed',
        419 => 'bad_request',
        422 => 'invalid',
        429 => 'too_many_requests',
    ];

    public const MESSAGES = [
        400 => 'The request could not be read.',
        401 => 'A valid API token is required.',
        403 => 'This client may not do that.',
        404 => 'Not found.',
        405 => 'That method is not allowed here.',
        422 => 'Some fields are not valid.',
        429 => 'Too many requests. Wait and try again.',
    ];

    /** @param  array<string, mixed>|null  $fields */
    public static function response(int $status, ?string $message = null, ?array $fields = null): JsonResponse
    {
        $error = [
            'code' => self::CODES[$status] ?? ($status >= 500 ? 'server_error' : 'error'),
            'message' => $message ?? self::MESSAGES[$status] ?? 'Something went wrong. Try again later.',
        ];

        if ($fields !== null && $fields !== []) {
            $error['fields'] = $fields;
        }

        return new JsonResponse(['error' => $error], $status);
    }
}
