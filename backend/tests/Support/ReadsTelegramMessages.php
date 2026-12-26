<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Jobs\SendOrderTelegramNotificationJob;
use App\Services\Notification\TelegramService;
use Mockery;

/**
 * Reads the messages about orders the way the admin does.
 */
trait ReadsTelegramMessages
{
    /**
     * Runs a job that Bus::fake() or Queue::fake() has kept. Without Http::fake(), because that forgets the requests that the
     * test has already recorded.
     *
     * @return array<int|string, string> see readMessage()
     */
    private function messageOf(SendOrderTelegramNotificationJob $job): array
    {
        config(['app.name' => 'TopUpKH']);
        $html = null;
        $telegram = Mockery::mock(TelegramService::class);
        $telegram->shouldReceive('send')->andReturnUsing(function (string $message, bool $isHtml = false) use (&$html): void {
            $this->assertTrue($isHtml);
            $this->assertNull($html, 'The job has sent more than one message.');
            $html = $message;
        });

        $job->handle($telegram);

        $this->assertNotNull($html, 'The job has sent nothing.');

        return $this->readMessage($html);
    }

    /**
     * Telegram refuses a text that breaks its rules for HTML, and then the admin gets nothing. So this accepts only closed
     * tags that are not inside of each other, and only the entities that Telegram knows.
     *
     * @see https://core.telegram.org/bots/api#html-style
     *
     * @return array<int|string, string> first the lines without a label, then the values by their labels
     */
    private function readMessage(string $html): array
    {
        $text = '(?:[^<>&]|&(?:lt|gt|amp|quot|#\d+|#x[\dA-Fa-f]+);)++';
        $this->assertMatchesRegularExpression("~\\A(?:{$text}|<b>{$text}</b>|<code>{$text}</code>)++\\z~u", $html);

        $message = [];
        foreach (explode("\n", $html) as $line) {
            if (preg_match('~\A([\w ]+): <code>(.+)</code>\z~u', $line, $parts) === 1) {
                $message[$parts[1]] = html_entity_decode($parts[2]);
            } else {
                $message[] = html_entity_decode(strip_tags($line));
            }
        }

        return $message;
    }
}
