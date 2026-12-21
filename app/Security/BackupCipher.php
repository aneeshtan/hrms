<?php

namespace App\Security;

use RuntimeException;

/**
 * Streaming authenticated encryption for database backups (libsodium secretstream, XChaCha20-Poly1305), so a dump of
 * any size is encrypted in fixed chunks without loading it into memory. Truncation, reordering and tampering are all
 * detected on decryption. The key is kept apart from the data vault keys and must also be stored off the server.
 *
 * File format: "WSBK1" . header[24] . chunk... where each chunk is a 64 KiB (or shorter, final) plaintext block plus
 * its 17-byte authentication overhead, and the last chunk carries the FINAL tag.
 */
final class BackupCipher
{
    private const MAGIC = 'WSBK1';

    private const CHUNK_BYTES = 65536;

    public function __construct(private readonly string $key)
    {
        if (strlen($key) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
            throw new RuntimeException('The backup encryption key must be 32 bytes.');
        }
    }

    /**
     * The configured key, written as "base64:KEY" in HR_BACKUP_KEY.
     */
    public static function fromConfig(string $encodedKey): self
    {
        $raw = str_starts_with($encodedKey, 'base64:') ? base64_decode(substr($encodedKey, 7), true) : false;

        if ($raw === false || $raw === '') {
            throw new RuntimeException('HR_BACKUP_KEY is missing or not in the form base64:KEY.');
        }

        return new self($raw);
    }

    public static function generateKey(): string
    {
        return 'base64:'.base64_encode(sodium_crypto_secretstream_xchacha20poly1305_keygen());
    }

    public function encryptFile(string $source, string $destination): void
    {
        [$input, $output] = $this->open($source, $destination);

        try {
            [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($this->key);
            fwrite($output, self::MAGIC.$header);
            $chunk = (string) fread($input, self::CHUNK_BYTES);

            do {
                $next = feof($input) ? '' : (string) fread($input, self::CHUNK_BYTES);
                $tag = $next === '' && feof($input)
                    ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
                    : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
                fwrite($output, sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, '', $tag));
                $chunk = $next;
            } while ($tag !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
        } finally {
            fclose($input);
            fclose($output);
        }
    }

    public function decryptFile(string $source, string $destination): void
    {
        [$input, $output] = $this->open($source, $destination);

        try {
            $header = (string) fread($input, strlen(self::MAGIC) + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);

            if (! str_starts_with($header, self::MAGIC) || strlen($header) !== strlen(self::MAGIC) + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
                throw new RuntimeException('This file is not an encrypted backup made by this app.');
            }

            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(substr($header, strlen(self::MAGIC)), $this->key);
            $finished = false;

            while (! $finished && ($chunk = (string) fread($input, self::CHUNK_BYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES)) !== '') {
                $result = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $chunk);

                if ($result === false) {
                    throw new RuntimeException('The backup could not be decrypted: wrong key, or the file was changed.');
                }

                [$plain, $tag] = $result;
                fwrite($output, $plain);
                $finished = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
            }

            if (! $finished || fread($input, 1) !== '') {
                throw new RuntimeException('The backup is incomplete or has extra data after its end.');
            }
        } finally {
            fclose($input);
            fclose($output);
        }
    }

    /**
     * @return array{0: resource, 1: resource}
     */
    private function open(string $source, string $destination): array
    {
        $input = @fopen($source, 'rb');

        if ($input === false) {
            throw new RuntimeException("Cannot read {$source}.");
        }

        $output = @fopen($destination, 'xb');

        if ($output === false) {
            fclose($input);

            throw new RuntimeException("Cannot create {$destination}; it may already exist.");
        }

        return [$input, $output];
    }
}
