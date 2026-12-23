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
