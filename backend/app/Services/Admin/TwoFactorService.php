<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\User;
use App\Support\ServiceMode;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use SensitiveParameter;

/**
 * TOTP (RFC 6238) with the usual 30 second step and 6 digits. No dependency: one HMAC and a base32 alphabet.
 */
class TwoFactorService
{
    private const string ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private const int PERIOD_SECONDS = 30;

    private const int WINDOW_STEPS = 1;

    /**
     * Mock mode has nothing worth a code: no real payment and no real supplier. Production always asks for it.
     */
    public static function isEnforced(): bool
    {
        return ! ServiceMode::isMock() || app()->environment('production');
    }

    public function generateSecret(): string
    {
        return $this->base32Encode(random_bytes(20));
    }

    public function uri(string $email, #[SensitiveParameter] string $secret): string
    {
        $issuer = rawurlencode('TopUpKH');
        $label = rawurlencode("TopUpKH:{$email}");

        return "otpauth://totp/{$label}?secret={$secret}&issuer={$issuer}&algorithm=SHA1&digits=6&period=".self::PERIOD_SECONDS;
    }

    public function verify(#[SensitiveParameter] string $secret, #[SensitiveParameter] string $code): bool
    {
        $code = trim($code);

        if (preg_match('/^\d{6}$/D', $code) !== 1 || $secret === '') {
            return false;
        }

        $key = $this->base32Decode($secret);

        if ($key === null) {
            return false;
        }

        $step = intdiv(Carbon::now()->timestamp, self::PERIOD_SECONDS);

        for ($offset = -self::WINDOW_STEPS; $offset <= self::WINDOW_STEPS; $offset++) {
            $hash = hash_hmac('sha1', pack('N*', 0).pack('N*', $step + $offset), $key, true);
            $index = ord($hash[19]) & 0x0F;
            $value = ((ord($hash[$index]) & 0x7F) << 24)
                | ((ord($hash[$index + 1]) & 0xFF) << 16)
                | ((ord($hash[$index + 2]) & 0xFF) << 8)
                | (ord($hash[$index + 3]) & 0xFF);

            if (hash_equals(sprintf('%06d', $value % 1_000_000), $code)) {
                return true;
            }
        }

        return false;
    }

    public function verifyForUser(User $user, #[SensitiveParameter] string $code): bool
    {
        if ($user->two_factor_confirmed_at === null || $user->two_factor_secret === null) {
            return false;
        }

        try {
            return $this->verify($user->two_factor_secret, $code);
        } catch (DecryptException) {
            return false;
        }
    }

    /**
     * The current code for a secret. Only for tests and the setup command.
     */
    public function codeAt(string $secret, int $timestamp): string
    {
        $key = $this->base32Decode($secret) ?? '';
        $hash = hash_hmac('sha1', pack('N*', 0).pack('N*', intdiv($timestamp, self::PERIOD_SECONDS)), $key, true);
        $index = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$index]) & 0x7F) << 24)
            | ((ord($hash[$index + 1]) & 0xFF) << 16)
            | ((ord($hash[$index + 2]) & 0xFF) << 8)
            | (ord($hash[$index + 3]) & 0xFF);

        return sprintf('%06d', $value % 1_000_000);
    }

    private function base32Encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $secret = '';
        foreach (str_split($bits, 5) as $chunk) {
            if (strlen($chunk) < 5) {
                $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            }
            $secret .= self::ALPHABET[bindec($chunk)];
        }

        return $secret;
    }

    private function base32Decode(#[SensitiveParameter] string $secret): ?string
    {
        $secret = strtoupper(preg_replace('/[\s=]+/', '', $secret) ?? '');
        $bits = '';

        foreach (str_split($secret) as $character) {
            $position = strpos(self::ALPHABET, $character);
            if ($position === false) {
                return null;
            }
            $bits .= str_pad(decbin($position), 5, '0', STR_PAD_LEFT);
        }

        $bytes = '';
        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) === 8) {
                $bytes .= chr((int) bindec($chunk));
            }
        }

        return $bytes;
    }
}
