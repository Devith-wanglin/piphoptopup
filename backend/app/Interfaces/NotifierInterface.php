<?php

declare(strict_types=1);

namespace App\Interfaces;

interface NotifierInterface
{
    /**
     * Send a message to the admin. Any exception thrown means that it was not delivered.
     *
     * @param  bool  $isHtml  false for plain text. In HTML, every value must be escaped, or Telegram refuses the message.
     */
    public function send(string $message, bool $isHtml = false): void;
}
