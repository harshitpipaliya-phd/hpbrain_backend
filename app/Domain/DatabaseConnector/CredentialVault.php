<?php

declare(strict_types=1);

namespace App\Domain\DatabaseConnector;

use Illuminate\Contracts\Encryption\DecryptException;

/**
 * Seals external-database credentials with the application key (Laravel's
 * Encrypter: AES-256-CBC + HMAC). The ciphertext is the only form that is ever
 * stored. Key rotation is handled by Laravel's APP_PREVIOUS_KEYS: old rows
 * still decrypt, and re-saving credentials re-encrypts under the current key.
 *
 * No method here returns, logs or exposes plaintext except open(), used inside
 * a single request to connect.
 */
final class CredentialVault
{
    /** @param array{username: string, password: string} $secret */
    public function seal(array $secret): string
    {
        return app('encrypter')->encryptString(json_encode([
            'username' => (string) $secret['username'],
            'password' => (string) $secret['password'],
        ], JSON_UNESCAPED_UNICODE) ?: '{}');
    }

    /** @return array{username: string, password: string} */
    public function open(?string $sealed): array
    {
        if ($sealed === null || $sealed === '') {
            throw new ConnectorException('credentials_missing', 'No credentials are stored for this connection. Update the credentials to reconnect.');
        }

        try {
            $data = json_decode(app('encrypter')->decryptString($sealed), true);
        } catch (DecryptException) {
            throw new ConnectorException('credentials_unreadable', 'The stored credentials could not be decrypted (the application key changed). Re-enter the credentials.');
        }

        return ['username' => (string) ($data['username'] ?? ''), 'password' => (string) ($data['password'] ?? '')];
    }

    /** "ab***" — enough to recognise an account, not enough to use it. */
    public function hint(string $username): string
    {
        $u = trim($username);

        return $u === '' ? '' : mb_substr($u, 0, 2).'***';
    }
}
