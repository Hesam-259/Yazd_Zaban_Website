<?php

namespace App\Services\Sms;

/** In-memory driver. Registered only for automated tests. */
class ArraySmsDriver implements SmsDriver
{
    public array $sent = [];

    public function send(string $phone, string $message): void
    {
        $this->sent[] = compact('phone', 'message');
    }

    public function name(): string
    {
        return 'array';
    }
}
