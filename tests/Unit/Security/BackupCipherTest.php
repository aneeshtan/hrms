<?php

namespace Tests\Unit\Security;

use App\Security\BackupCipher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Encrypted backups leave the server, so a copy must decrypt exactly, and any change, cut or wrong key must be refused.
 */
class BackupCipherTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/backup-cipher-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory.'/*') ?: []);
        rmdir($this->directory);
        parent::tearDown();
    }

    /**
     * @return array<string, array{int}>
     */
    public static function sizes(): array
    {
        return ['empty' => [0], 'small' => [1000], 'exactly one chunk' => [65536], 'several chunks' => [200000]];
    }

    #[DataProvider('sizes')]
    public function test_a_backup_decrypts_to_exactly_what_was_encrypted(int $size): void
    {
        $cipher = BackupCipher::fromConfig(BackupCipher::generateKey());
        $plain = $size > 0 ? random_bytes($size) : '';
        file_put_contents($this->directory.'/dump', $plain);

        $cipher->encryptFile($this->directory.'/dump', $this->directory.'/dump.enc');
        $cipher->decryptFile($this->directory.'/dump.enc', $this->directory.'/restored');

        $this->assertSame($plain, file_get_contents($this->directory.'/restored'));
    }

    public function test_the_stored_file_does_not_reveal_the_dump(): void
    {
        $this->encrypt(BackupCipher::fromConfig(BackupCipher::generateKey()), 'INSERT INTO `users` VALUES (1,\'aisha@example.com\');');

        $this->assertStringNotContainsString('aisha@example.com', (string) file_get_contents($this->directory.'/dump.enc'));
    }

    public function test_the_wrong_key_is_refused(): void
    {
        $this->encrypt(BackupCipher::fromConfig(BackupCipher::generateKey()), 'secret rows');

        $this->expectException(RuntimeException::class);
        BackupCipher::fromConfig(BackupCipher::generateKey())->decryptFile($this->directory.'/dump.enc', $this->directory.'/restored');
    }

    public function test_a_changed_backup_is_refused(): void
    {
        $cipher = BackupCipher::fromConfig(BackupCipher::generateKey());
        $this->encrypt($cipher, str_repeat('row;', 1000));
        $bytes = (string) file_get_contents($this->directory.'/dump.enc');
        $bytes[100] = chr(ord($bytes[100]) ^ 1);
        file_put_contents($this->directory.'/dump.enc', $bytes);

        $this->expectException(RuntimeException::class);
        $cipher->decryptFile($this->directory.'/dump.enc', $this->directory.'/restored');
    }

    public function test_a_cut_off_backup_is_refused(): void
    {
        $cipher = BackupCipher::fromConfig(BackupCipher::generateKey());
        $this->encrypt($cipher, random_bytes(200000));
        $bytes = (string) file_get_contents($this->directory.'/dump.enc');
        file_put_contents($this->directory.'/dump.enc', substr($bytes, 0, 5 + 24 + 65536 + 17));

        $this->expectExceptionMessage('incomplete');
        $cipher->decryptFile($this->directory.'/dump.enc', $this->directory.'/restored');
    }

    public function test_a_key_not_in_the_expected_form_is_refused(): void
    {
        $this->expectException(RuntimeException::class);
        BackupCipher::fromConfig('');
    }

    private function encrypt(BackupCipher $cipher, string $plain): void
    {
        file_put_contents($this->directory.'/dump', $plain);
        $cipher->encryptFile($this->directory.'/dump', $this->directory.'/dump.enc');
    }
}
