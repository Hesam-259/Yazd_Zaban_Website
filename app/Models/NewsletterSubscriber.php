<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NewsletterSubscriber extends Model
{
    protected $fillable = ['email', 'locale', 'token', 'consented_at', 'unsubscribed_at', 'ip_address'];

    protected function casts(): array
    {
        return ['consented_at' => 'datetime', 'unsubscribed_at' => 'datetime'];
    }

    public function isActive(): bool
    {
        return $this->unsubscribed_at === null;
    }
}
