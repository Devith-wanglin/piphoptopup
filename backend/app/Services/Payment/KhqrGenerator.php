<?php

declare(strict_types=1);

namespace App\Services\Payment;

use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Builds a dynamic KHQR like the official NBC SDK (npm package bakong-khqr) does. Bakong has no endpoint for this:
 * a KHQR is an EMV text of tag, length and value, with a CRC-16 at the end.
 */
class KhqrGenerator
{
    private const string CURRENCY_KHR = '116';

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
