<?php

namespace App\Security;

use RuntimeException;

/**
 * Vault failures. Messages never contain key material or plaintext.
 */
final class DataVaultException extends RuntimeException
{
    public static function missingCurrentKey(): self
    {
        return new self('HR_DATA_KEY_ID does not match any key in HR_DATA_KEYS. Generate one with php artisan hr:data-key:generate.');
    }

    public static function malformedKeyList(): self
    {
        return new self('HR_DATA_KEYS must be a comma-separated list of "id:base64:KEY" entries.');
    }

    public static function invalidKey(string $keyId): self
    {
        return new self("Data key [{$keyId}] must be a valid identifier with a base64-encoded 32-byte key.");
    }

    public static function duplicateKey(string $keyId): self
    {
        return new self("Data key [{$keyId}] is listed more than once.");
    }

    public static function malformedPayload(): self
    {
        return new self('The encrypted value is not a vault payload.');
    }

    public static function unknownKey(string $keyId): self
    {
        return new self("The encrypted value uses data key [{$keyId}], which is not configured.");
    }

    public static function tampered(): self
    {
        return new self('The encrypted value failed authentication and was not decrypted.');
    }

    public static function encryptionFailed(): self
    {
        return new self('The value could not be encrypted.');
    }
}
