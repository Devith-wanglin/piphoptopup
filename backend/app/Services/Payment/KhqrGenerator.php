<?php

declare(strict_types=1);

namespace App\Services\Payment;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;

/**
 * Builds a dynamic KHQR like the official NBC SDK (npm package bakong-khqr) does. Bakong has no endpoint for this:
 * a KHQR is an EMV text of tag, length and value, with a CRC-16 at the end.
 */
class KhqrGenerator
{
    private const string CURRENCY_KHR = '116';

    private const string CURRENCY_USD = '840';

    // "Miscellaneous", the default of the SDK.
    private const string MERCHANT_CATEGORY = '5999';

    /**
     * @throws InvalidArgumentException
     */
    public function dynamicKhr(
        string $accountId,
        string $merchantName,
        string $merchantCity,
        int $amountKhr,
        string $billNumber,
        CarbonInterface $createdAt,
        CarbonInterface $expiresAt,
    ): string {
        if (preg_match('/^[^@\s]+@[^@\s]+$/', $accountId) !== 1) {
            throw new InvalidArgumentException('The Bakong account ID must look like name@bank.');
        }

        if ($amountKhr <= 0) {
            throw new InvalidArgumentException('The amount of a dynamic KHQR must be positive.');
        }

        $khqr = implode('', [
            $this->field('00', '01'),
            // 12 = dynamic. Bakong cannot check the payment of a static QR.
            $this->field('01', '12'),
            $this->field('29', $this->text('00', 'account ID', $accountId, 32)),
            $this->field('52', self::MERCHANT_CATEGORY),
            $this->field('53', self::CURRENCY_KHR),
            $this->field('54', (string) $amountKhr),
            $this->field('58', 'KH'),
            $this->text('59', 'merchant name', $merchantName, 25),
            $this->text('60', 'merchant city', $merchantCity, 15),
            $this->field('62', $this->text('01', 'bill number', $billNumber, 25)),
            $this->field('99', $this->milliseconds('00', $createdAt).$this->milliseconds('01', $expiresAt)),
            // The checksum covers its own tag and length.
            '6304',
        ]);

        return $khqr.$this->crc16($khqr);
    }

    /**
     * What a KHQR asks for, to check one that somebody else has built.
     *
     * @return array{account_id: string|null, merchant_id: string|null, currency: string|null, amount: string|null, expires_at: CarbonInterface|null}
     *
     * @throws InvalidArgumentException when the text is not a whole KHQR, or does not say clearly who gets the money
     */
    public function read(string $khqr): array
    {
        if (strcasecmp(substr($khqr, -4), $this->crc16(substr($khqr, 0, -4))) !== 0) {
            throw new InvalidArgumentException('The text is not a KHQR, or a part of it is missing.');
        }

        $fields = $this->fields($khqr);

        // 29 is the account of a person, 30 the account of a merchant. With both, a bank could pay the one we did not check.
        if (isset($fields['29'], $fields['30'])) {
            throw new InvalidArgumentException('The KHQR names two accounts.');
        }

        $account = $this->fields($fields['29'] ?? $fields['30'] ?? '');
        $expiresAt = $this->fields($fields['99'] ?? '')['01'] ?? null;

        return [
            'account_id' => $account['00'] ?? null,
            // A bank can use one account ID for all its customers. Then only this number says who gets the money.
            'merchant_id' => $account['01'] ?? null,
            'currency' => [self::CURRENCY_KHR => 'KHR', self::CURRENCY_USD => 'USD'][$fields['53'] ?? ''] ?? null,
            'amount' => $fields['54'] ?? null,
            'expires_at' => is_numeric($expiresAt) ? Date::createFromTimestampMs($expiresAt) : null,
        ];
    }

    /**
     * @return array<string, string> by tag
     */
    private function fields(string $text): array
    {
        $fields = [];

        while (preg_match('/^(\d{2})(\d{2})/', $text, $matches) === 1) {
            $fields[$matches[1]] = mb_substr($text, 4, (int) $matches[2]);
            $text = mb_substr($text, 4 + (int) $matches[2]);
        }

        return $fields;
    }

    private function text(string $tag, string $name, string $value, int $maxLength): string
    {
        if ($value === '' || mb_strlen($value) > $maxLength) {
            throw new InvalidArgumentException("The {$name} of a KHQR must have 1 to {$maxLength} characters.");
        }

        return $this->field($tag, $value);
    }

    private function milliseconds(string $tag, CarbonInterface $time): string
    {
        return $this->field($tag, (string) $time->getTimestampMs());
    }

    private function field(string $tag, string $value): string
    {
        return $tag.sprintf('%02d', mb_strlen($value)).$value;
    }

    /**
     * CRC-16/CCITT-FALSE, as 4 uppercase hex digits.
     */
    private function crc16(string $text): string
    {
        $crc = 0xFFFF;

        foreach (unpack('C*', $text) as $byte) {
            $crc ^= $byte << 8;

            for ($bit = 0; $bit < 8; $bit++) {
                $crc = (($crc & 0x8000) !== 0 ? ($crc << 1) ^ 0x1021 : $crc << 1) & 0xFFFF;
            }
        }

        return sprintf('%04X', $crc);
    }
}
