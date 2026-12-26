<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class KavenegarSmsDriver implements SmsDriver
{
    public function __construct(
        private string $apiKey,
        private string $sender,
        private string $baseUrl = 'https://api.kavenegar.com/v1',
    ) {}

    public function send(string $phone, string $message): void
    {
        if ($this->apiKey === '' || $this->sender === '') {
            throw new RuntimeException('Kavenegar SMS credentials are not configured.');
        }
        $response = Http::timeout(15)->asForm()->post(
            rtrim($this->baseUrl, '/').'/'.$this->apiKey.'/sms/send.json',
            ['receptor' => $phone, 'sender' => $this->sender, 'message' => $message]
        );
        if (! $response->successful() || (int) $response->json('return.status') !== 200) {
            throw new RuntimeException('SMS provider rejected the message.');
        }
    }

    public function name(): string
    {
        return 'kavenegar';
    }
}
