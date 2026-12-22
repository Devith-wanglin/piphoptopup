<?php

declare(strict_types=1);

namespace App\Interfaces;

interface NotifierInterface
{
    /**
     * Send a plain-text message to the admin. Any exception thrown means that it was not delivered.
     */
    public function send(string $message): void;
}
