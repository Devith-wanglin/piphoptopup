<?php

declare(strict_types=1);

namespace App\Services\Supplier;

/**
 * What we know about the reseller API of Smile.one: how to sign a request, and how to recognize a success.
 *
 * UNVERIFIED: Smile.one publishes no documentation for resellers. Everything here comes from public clients of other
 * shops that agree with each other. Before real customers use it, compare it with the documents that Smile.one sends
 * with the key, and try it with one small order.
 */
class SmileOneProtocol
{
    /**
     * @param  array<string, string>  $fields
     * @return array<string, string> the complete form with its signature
     */
    public function sign(array $fields): array
    {
        $fields = [
            ...$fields,
            'uid' => (string) config('services.smileone.uid'),
            'email' => (string) config('services.smileone.email'),
            'product' => 'mobilelegends',
            'time' => (string) now()->timestamp,
        ];
        ksort($fields);
        $text = '';

        foreach ($fields as $name => $value) {
            $text .= "{$name}={$value}&";
        }

        return [...$fields, 'sign' => md5(md5($text.config('services.smileone.api_key')))];
    }

    /**
     * The status is part of the body and can be a number or a text. No client explains the other values.
     *
     * @param  array<mixed>  $answer
     */
    public function isSuccess(array $answer): bool
    {
        return in_array($answer['status'] ?? null, [200, '200'], true);
    }
}
