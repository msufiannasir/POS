<?php

namespace App\Support;

/**
 * Symmetric encryption for backup files BEFORE they leave the server (decision #3: backups hold
 * customer + sales data). Pure-PHP (openssl) so it works on Hostinger with no exec — matching the
 * pure-PHP CompanyBackup exporter. The key lives only in config/.env, never in OneDrive, so a
 * OneDrive compromise exposes nothing.
 *
 * Format of an encrypted blob:  "TPOSENC1" (8 bytes magic) + IV (16 bytes) + AES-256-CBC ciphertext
 * The key is sha256(passphrase) -> 32 raw bytes, so any passphrase length is accepted.
 */
class BackupCrypto
{
    private const MAGIC  = 'TPOSENC1';
    private const CIPHER = 'aes-256-cbc';

    public static function isConfigured(): bool
    {
        return (string) config('onedrive.backup_key') !== '';
    }

    private static function key(): string
    {
        $pass = (string) config('onedrive.backup_key');
        if ($pass === '') {
            throw new \RuntimeException('BACKUP_ENCRYPTION_KEY is not set — refusing to upload an unencrypted backup.');
        }
        return hash('sha256', $pass, true); // 32 raw bytes
    }

    /** Encrypt an in-memory string (the .sql). Returns the ciphertext blob (magic+iv+data). */
    public static function encrypt(string $plaintext): string
    {
        $iv  = random_bytes(16);
        $out = openssl_encrypt($plaintext, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv);
        if ($out === false) {
            throw new \RuntimeException('Backup encryption failed.');
        }
        return self::MAGIC . $iv . $out;
    }

    /** Decrypt a blob produced by encrypt(). Used by the restore path / verification. */
    public static function decrypt(string $blob): string
    {
        if (substr($blob, 0, strlen(self::MAGIC)) !== self::MAGIC) {
            throw new \RuntimeException('Not a Techsols encrypted backup (bad magic header).');
        }
        $iv   = substr($blob, strlen(self::MAGIC), 16);
        $data = substr($blob, strlen(self::MAGIC) + 16);
        $out  = openssl_decrypt($data, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv);
        if ($out === false) {
            throw new \RuntimeException('Backup decryption failed (wrong key or corrupt file).');
        }
        return $out;
    }
}
