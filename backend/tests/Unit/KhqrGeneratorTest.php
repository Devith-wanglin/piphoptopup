<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Payment\KhqrGenerator;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class KhqrGeneratorTest extends TestCase
{
    #[DataProvider('officialVectors')]
    public function test_it_builds_the_same_khqr_as_the_official_sdk(array $input, string $khqr, string $md5): void
    {
        $actual = $this->generate(...$input);

        $this->assertSame($khqr, $actual);
        $this->assertSame($md5, md5($actual));
    }

    /**
     * Made with bakong-khqr 1.0.20 from npm: generateIndividual() at 2030-01-01 12:00 UTC, valid for 30 minutes.
     *
     * @return array<string, array{array<string, int|string>, string, string}>
     */
    public static function officialVectors(): array
    {
        return [
            'typical order' => [
                ['accountId' => 'shop_kh@devb', 'merchantName' => 'TopUp Shop', 'merchantCity' => 'Phnom Penh', 'amountKhr' => 4000, 'billNumber' => 'TKH-20300101-0001'],
                '00020101021229160012shop_kh@devb520459995303116540440005802KH5910TopUp Shop6010Phnom Penh62210117TKH-20300101-00019934001318934992000000113189350100000063049BB8',
                '1a2b0947c1bec5b729c42cd18b1c5171',
            ],
            'short values' => [
                ['accountId' => 'a@b', 'merchantName' => 'X', 'merchantCity' => 'Siam Reap', 'amountKhr' => 100, 'billNumber' => 'TKH-20300101-10000'],
                '00020101021229070003a@b52045999530311654031005802KH5901X6009Siam Reap62220118TKH-20300101-100009934001318934992000000113189350100000063049E40',
                'ee673fa9e4a722d6613b1b5795a2e4d0',
            ],
            'large amount' => [
                ['accountId' => 'jonhsmith@nbcq', 'merchantName' => 'Jonh Smith', 'merchantCity' => 'PHNOM PENH', 'amountKhr' => 140000, 'billNumber' => 'TKH-20300101-0099'],
                '00020101021229180014jonhsmith@nbcq52045999530311654061400005802KH5910Jonh Smith6010PHNOM PENH62210117TKH-20300101-0099993400131893499200000011318935010000006304CAB5',
                '075bbd9f9dd132090b8b8c4d8e1ad0ad',
            ],
        ];
    }

    /**
     * @param  array{string, string|null, string, string}  $expected  account, merchant, currency and amount
     */
    #[DataProvider('officialKhqrs')]
    public function test_it_reads_a_khqr_of_the_official_sdk(string $khqr, array $expected): void
    {
        $actual = (new KhqrGenerator)->read($khqr);

        $this->assertSame($expected, [$actual['account_id'], $actual['merchant_id'], $actual['currency'], $actual['amount']]);
        $this->assertSame('2030-01-01T12:03:00Z', $actual['expires_at']->toIso8601ZuluString());
    }

    /**
     * Made with bakong-khqr 1.0.20 from npm: generateIndividual() and generateMerchant() at 2030-01-01 12:00 UTC, valid for
     * 3 minutes.
     *
     * @return array<string, array{string, array{string, string|null, string, string}}>
     */
    public static function officialKhqrs(): array
    {
        return [
            'dollars' => ['00020101021229160012shop_kh@devb52045999530384054040.995802KH5910TopUp Shop6010Phnom Penh62210117TKH-20300101-0001993400131893499200000011318934993800006304E3DE', ['shop_kh@devb', null, 'USD', '0.99']],
            'riel' => ['00020101021229160012shop_kh@devb520459995303116540440005802KH5910TopUp Shop6010Phnom Penh62210117TKH-20300101-0001993400131893499200000011318934993800006304FCB8', ['shop_kh@devb', null, 'KHR', '4000']],
            'merchant' => ['00020101021230380012shop_kh@devb01061234560208Dev Bank52045999530384054040.995802KH5910TopUp Shop6010Phnom Penh62210117TKH-20300101-0001993400131893499200000011318934993800006304154D', ['shop_kh@devb', '123456', 'USD', '0.99']],
            'Khmer name' => ['00020101021229160012shop_kh@devb52045999530384054040.995802KH5909ហាង TopUp6010Phnom Penh62210117TKH-20300101-000199340013189349920000001131893499380000630452C7', ['shop_kh@devb', null, 'USD', '0.99']],
        ];
    }

    public function test_it_reads_what_is_there_when_a_khqr_has_no_amount_and_no_expiry(): void
    {
        // A static QR: 000201 010211 29160012shop_kh@devb 5204 5999 5303840 5802KH 5901X 6009Siam Reap 6304 and the CRC.
        $khqr = '00020101021129160012shop_kh@devb5204599953038405802KH5901X6009Siam Reap6304';
        $crc = (new \ReflectionMethod(KhqrGenerator::class, 'crc16'))->invoke(new KhqrGenerator, $khqr);

        $this->assertSame(
            ['account_id' => 'shop_kh@devb', 'merchant_id' => null, 'currency' => 'USD', 'amount' => null, 'expires_at' => null],
            (new KhqrGenerator)->read($khqr.$crc),
        );
    }

    #[DataProvider('brokenKhqrs')]
    public function test_it_reads_nothing_from_a_text_that_is_not_a_whole_khqr(string $text): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new KhqrGenerator)->read($text);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function brokenKhqrs(): array
    {
        return [
            'nothing' => [''],
            'an address' => ['https://example.com/qr.png'],
            'another amount' => ['00020101021229160012shop_kh@devb52045999530384054049.995802KH5910TopUp Shop6010Phnom Penh62210117TKH-20300101-0001993400131893499200000011318934993800006304E3DE'],
        ];
    }

    #[DataProvider('unusableInput')]
    public function test_it_refuses_input_that_would_give_a_qr_nobody_can_pay(array $input): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->generate(...$input);
    }

    /**
     * @return array<string, array{array<string, int|string>}>
     */
    public static function unusableInput(): array
    {
        return [
            'no account' => [['accountId' => '']],
            'account without a bank' => [['accountId' => 'shop_kh']],
            'account that is too long' => [['accountId' => str_repeat('a', 30).'@bank']],
            'no merchant name' => [['merchantName' => '']],
            'merchant name that is too long' => [['merchantName' => str_repeat('a', 26)]],
            'no amount' => [['amountKhr' => 0]],
        ];
    }

    private function generate(
        string $accountId = 'shop_kh@devb',
        string $merchantName = 'TopUp Shop',
        string $merchantCity = 'Phnom Penh',
        int $amountKhr = 4000,
        string $billNumber = 'TKH-20300101-0001',
    ): string {
        $now = CarbonImmutable::parse('2030-01-01 12:00:00', 'UTC');

        return (new KhqrGenerator)->dynamicKhr($accountId, $merchantName, $merchantCity, $amountKhr, $billNumber, $now, $now->addMinutes(30));
    }
}
