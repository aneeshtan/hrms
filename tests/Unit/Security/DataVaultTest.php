<?php

namespace Tests\Unit\Security;

use App\Security\DataVault;
use App\Security\DataVaultException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DataVaultTest extends TestCase
{
    public function test_decrypts_what_it_encrypted_without_storing_the_plaintext(): void
    {
        $vault = new DataVault(['k1' => self::key(1)], 'k1');

        $payload = $vault->encrypt('mail-app-password');

        $this->assertStringStartsWith('vault:k1:', $payload);
        $this->assertStringNotContainsString('mail-app-password', $payload);
        $this->assertSame('mail-app-password', $vault->decrypt($payload));
    }

    public function test_encrypting_the_same_value_twice_produces_different_payloads(): void
    {
        $vault = new DataVault(['k1' => self::key(1)], 'k1');

        $firstPayload = $vault->encrypt('same value');

        $this->assertNotSame($firstPayload, $vault->encrypt('same value'));
    }

    public function test_rejects_a_modified_payload(): void
    {
        $vault = new DataVault(['k1' => self::key(1)], 'k1');
        [, , $encoded] = explode(':', $vault->encrypt('credential'), 3);
        $raw = base64_decode($encoded);
        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 0x01);

        $this->expectExceptionObject(DataVaultException::tampered());

        $vault->decrypt('vault:k1:'.base64_encode($raw));
    }

    public function test_rejects_a_payload_relabelled_to_another_key(): void
    {
        $vault = new DataVault(['k1' => self::key(1), 'k2' => self::key(2)], 'k1');
        $payload = $vault->encrypt('credential');

        $this->expectExceptionObject(DataVaultException::tampered());

        $vault->decrypt(str_replace('vault:k1:', 'vault:k2:', $payload));
    }

    public function test_reads_values_written_with_a_previous_key_and_flags_them_for_rotation(): void
    {
        $payload = (new DataVault(['old' => self::key(1)], 'old'))->encrypt('credential');
        $rotatedVault = new DataVault(['old' => self::key(1), 'new' => self::key(2)], 'new');

        $decrypted = $rotatedVault->decrypt($payload);

        $this->assertSame('credential', $decrypted);
        $this->assertTrue($rotatedVault->needsReencryption($payload));
        $this->assertFalse($rotatedVault->needsReencryption($rotatedVault->encrypt('credential')));
    }

    public function test_refuses_a_payload_whose_key_is_not_configured(): void
    {
        $payload = (new DataVault(['retired' => self::key(1)], 'retired'))->encrypt('credential');
        $vault = new DataVault(['current' => self::key(2)], 'current');

        $this->expectExceptionObject(DataVaultException::unknownKey('retired'));

        $vault->decrypt($payload);
    }

    public function test_refuses_a_value_that_is_not_a_vault_payload(): void
    {
        $vault = new DataVault(['k1' => self::key(1)], 'k1');

        $this->assertFalse($vault->isVaultPayload('plain text password'));
        $this->expectExceptionObject(DataVaultException::malformedPayload());

        $vault->decrypt('plain text password');
    }

    public function test_compresses_large_content_when_asked_and_reads_it_back(): void
    {
        $vault = new DataVault(['k1' => self::key(1)], 'k1');
        $html = str_repeat('<tr><td style="font-family:Calibri;color:#1f497d">Jebel Ali to Hamburg, 2 x 40HC</td></tr>', 200);

        $compressed = $vault->encrypt($html, compress: true);

        $this->assertStringStartsWith('vault:k1:z:', $compressed);
        $this->assertTrue($vault->isCompressed($compressed));
        $this->assertLessThan(strlen($vault->encrypt($html)) / 10, strlen($compressed));
        $this->assertSame($html, $vault->decrypt($compressed));
    }

    public function test_short_values_incompressible_values_and_values_not_asked_for_stay_uncompressed(): void
    {
        $vault = new DataVault(['k1' => self::key(1)], 'k1');
        $large = str_repeat('quotation ', 500);
        $random = random_bytes(4096);

        foreach ([$vault->encrypt('mail-app-password', compress: true), $vault->encrypt($large), $vault->encrypt($random, compress: true)] as $payload) {
            $this->assertFalse($vault->isCompressed($payload));
            $this->assertMatchesRegularExpression('/^vault:k1:[^:]+$/', $payload);
        }
        $this->assertSame($random, $vault->decrypt($vault->encrypt($random, compress: true)));
    }

    public function test_rejects_a_payload_whose_compression_marker_was_added_or_removed(): void
    {
        $vault = new DataVault(['k1' => self::key(1)], 'k1');
        $compressed = $vault->encrypt(str_repeat('rate sheet ', 500), compress: true);
        $plain = $vault->encrypt(str_repeat('rate sheet ', 500));

        foreach ([str_replace('vault:k1:z:', 'vault:k1:', $compressed), str_replace('vault:k1:', 'vault:k1:z:', $plain)] as $altered) {
            try {
                $vault->decrypt($altered);
                $this->fail('An altered compression marker was accepted.');
            } catch (DataVaultException $exception) {
                $this->assertEquals(DataVaultException::tampered(), $exception);
            }
        }
    }

    public function test_re_encryption_moves_a_value_to_the_current_key_and_keeps_its_compression(): void
    {
        $text = str_repeat('Dear Mahesh, please find our rates attached. ', 100);
        $old = new DataVault(['old' => self::key(1)], 'old');
        $vault = new DataVault(['old' => self::key(1), 'new' => self::key(2)], 'new');

        $compressed = $vault->reencrypt($old->encrypt($text, compress: true));
        $plain = $vault->reencrypt($old->encrypt($text));

        $this->assertStringStartsWith('vault:new:z:', $compressed);
        $this->assertStringStartsWith('vault:new:', $plain);
        $this->assertFalse($vault->isCompressed($plain));
        $this->assertSame($text, $vault->decrypt($compressed));
        $this->assertSame($text, $vault->decrypt($plain));
    }

    public function test_builds_from_a_configured_list_of_keys(): void
    {
        $keyList = ' old:base64:'.base64_encode(self::key(1)).', new:base64:'.base64_encode(self::key(2)).' ';

        $vault = DataVault::fromConfig($keyList, 'new');

        $this->assertStringStartsWith('vault:new:', $vault->encrypt('value'));
    }

    public function test_requires_the_current_key_to_be_listed(): void
    {
        $this->expectExceptionObject(DataVaultException::missingCurrentKey());

        DataVault::fromConfig('old:base64:'.base64_encode(self::key(1)), 'new');
    }

    /**
     * @return array<string, array{string, DataVaultException}>
     */
    public static function invalidKeyLists(): array
    {
        return [
            'key shorter than 32 bytes' => ['k1:base64:'.base64_encode(str_repeat('a', 16)), DataVaultException::invalidKey('k1')],
            'key that is not base64' => ['k1:base64:not*base64', DataVaultException::invalidKey('k1')],
            'entry without the base64 marker' => ['k1:'.base64_encode(self::key(1)), DataVaultException::malformedKeyList()],
            'identifier containing a space' => ['bad id:base64:'.base64_encode(self::key(1)), DataVaultException::invalidKey('bad id')],
            'identifier listed twice' => ['k1:base64:'.base64_encode(self::key(1)).',k1:base64:'.base64_encode(self::key(2)), DataVaultException::duplicateKey('k1')],
        ];
    }

    #[DataProvider('invalidKeyLists')]
    public function test_rejects_invalid_key_configuration(string $keyList, DataVaultException $expected): void
    {
        $this->expectExceptionObject($expected);

        DataVault::fromConfig($keyList, 'k1');
    }

    private static function key(int $byte): string
    {
        return str_repeat(chr($byte), 32);
    }
}
