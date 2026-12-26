<?php

namespace App\Services\Sms;

interface SmsDriver
{
    /** Send a transactional SMS. Throw on failure. */
    public function send(string $phone, string $message): void;

    public function name(): string;
}
