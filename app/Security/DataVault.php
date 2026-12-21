<?php

namespace App\Security;

/**
 * AES-256-GCM encryption for secrets and sensitive content, with versioned keys.
 *
 * Payload format: "vault:{keyId}:{base64(iv[12] . tag[16] . ciphertext)}". The key id is
 * bound into the authenticated data, so a payload cannot be relabelled to another key.
 *
 * Large content a caller asks to compress (email bodies) is deflated before it is encrypted, since ciphertext
 * cannot be compressed afterwards: "vault:{keyId}:z:{base64(...)}". The marker is bound into the authenticated data
 * too, so it cannot be added or stripped. Compression is opt-in because a value's compressed length says something
 * about its content; short secrets (passwords, keys, settings) are never compressed.
 */
final class DataVault
{
    private const PREFIX = 'vault';

    private const CIPHER = 'aes-256-gcm';

    private const IV_BYTES = 12;

    private const TAG_BYTES = 16;

    private const COMPRESSED = 'z';

    /** Below this size deflate saves too little to be worth it, so the value is stored as it is. */
    private const COMPRESS_MIN_BYTES = 1024;

    /**
     * @param  array<string, string>  $keys  Raw 32-byte keys by id.
     */
    public function __construct(
        private readonly array $keys,
        private readonly string $currentKeyId,
    ) {
        foreach ($keys as $id => $key) {
            if (! self::validKeyId((string) $id) || strlen($key) !== 32) {
                throw DataVaultException::invalidKey((string) $id);
            }
        }

        if (! isset($keys[$currentKeyId])) {
            throw DataVaultException::missingCurrentKey();
        }
    }

    public static function fromConfig(string $keyList, string $currentKeyId): self
    {
        $keys = [];

        foreach (array_filter(array_map('trim', explode(',', $keyList))) as $entry) {
            $parts = explode(':', $entry, 3);

            if (count($parts) !== 3 || $parts[1] !== 'base64') {
                throw DataVaultException::malformedKeyList();
            }

            [$id, , $encoded] = $parts;
            $raw = base64_decode($encoded, true);

            if ($raw === false) {
                throw DataVaultException::invalidKey($id);
            }

            if (isset($keys[$id])) {
                throw DataVaultException::duplicateKey($id);
            }

            $keys[$id] = $raw;
        }

        return new self($keys, $currentKeyId);
    }

    public static function validKeyId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,32}$/D', $id) === 1;
    }

    /**
     * A keyed hash for looking a value up without storing it (a phone number bound to a staff account). Keyed with the
     * current vault key, so the stored hash is useless without the vault.
     */
    public function blindIndex(string $purpose, string $value): string
    {
        return hash_hmac('sha256', $purpose.'|'.$value, $this->keys[$this->currentKeyId]);
    }

    /**
     * The value's blind index under every configured key, so lookups keep working across a key rotation.
     *
     * @return list<string>
     */
    public function blindIndexes(string $purpose, string $value): array
    {
        return array_values(array_map(static fn (string $key): string => hash_hmac('sha256', $purpose.'|'.$value, $key), $this->keys));
    }

    /**
     * @param  bool  $compress  Deflate first when that makes the value smaller. Only for large content, never secrets.
     */
    public function encrypt(string $plaintext, bool $compress = false): string
    {
        if ($compress && strlen($plaintext) >= self::COMPRESS_MIN_BYTES) {
            $deflated = gzdeflate($plaintext, 6);

            if ($deflated !== false && strlen($deflated) < strlen($plaintext)) {
                return $this->seal($deflated, true);
            }
        }

        return $this->seal($plaintext, false);
    }

    public function decrypt(string $payload): string
    {
        [$keyId, $compressed, $raw] = $this->parse($payload);

        $key = $this->keys[$keyId] ?? throw DataVaultException::unknownKey($keyId);

        $plaintext = openssl_decrypt(
            substr($raw, self::IV_BYTES + self::TAG_BYTES),
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            substr($raw, 0, self::IV_BYTES),
            substr($raw, self::IV_BYTES, self::TAG_BYTES),
            $this->associatedData($keyId, $compressed),
        );

        if ($plaintext === false) {
            throw DataVaultException::tampered();
        }

        if (! $compressed) {
            return $plaintext;
        }

        $inflated = gzinflate($plaintext);

        return $inflated === false ? throw DataVaultException::malformedPayload() : $inflated;
    }

    public function isVaultPayload(string $value): bool
    {
        return str_starts_with($value, self::PREFIX.':');
    }

    public function needsReencryption(string $payload): bool
    {
        return $this->parse($payload)[0] !== $this->currentKeyId;
    }

    public function isCompressed(string $payload): bool
    {
        return $this->parse($payload)[1];
    }

    /** The same value under the current key, compressed exactly when it was before (for key rotation). */
    public function reencrypt(string $payload): string
    {
        return $this->encrypt($this->decrypt($payload), $this->isCompressed($payload));
    }

    private function seal(string $plaintext, bool $compressed): string
    {
        $iv = random_bytes(self::IV_BYTES);
        $tag = '';

        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $this->keys[$this->currentKeyId],
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $this->associatedData($this->currentKeyId, $compressed),
            self::TAG_BYTES,
        );

        if ($ciphertext === false || strlen($tag) !== self::TAG_BYTES) {
            throw DataVaultException::encryptionFailed();
        }

        return $this->associatedData($this->currentKeyId, $compressed).':'.base64_encode($iv.$tag.$ciphertext);
    }

    /**
     * Base64 never holds ":", so a plain payload always has three parts and a compressed one four.
     *
     * @return array{0: string, 1: bool, 2: string} Key id, whether the plaintext was deflated, raw binary payload.
     */
    private function parse(string $payload): array
    {
        $parts = explode(':', $payload, 4);
        $compressed = count($parts) === 4 && $parts[2] === self::COMPRESSED;

        if ((count($parts) !== 3 && ! $compressed) || $parts[0] !== self::PREFIX || ! self::validKeyId($parts[1])) {
            throw DataVaultException::malformedPayload();
        }

        $raw = base64_decode($parts[$compressed ? 3 : 2], true);

        if ($raw === false || strlen($raw) < self::IV_BYTES + self::TAG_BYTES) {
            throw DataVaultException::malformedPayload();
        }

        return [$parts[1], $compressed, $raw];
    }

    private function associatedData(string $keyId, bool $compressed = false): string
    {
        return self::PREFIX.':'.$keyId.($compressed ? ':'.self::COMPRESSED : '');
    }
}
