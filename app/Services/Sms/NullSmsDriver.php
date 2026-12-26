<?php

namespace App\Services\Sms;

use RuntimeException;

class NullSmsDriver implements SmsDriver
{
    public function send(string $phone, string $message): void
    {
        throw new RuntimeException('No SMS provider is configured. OTP login cannot send codes.');
    }

    public function name(): string
    {
        return 'null';
    }
}
