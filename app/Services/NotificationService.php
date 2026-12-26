<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\PlatformNotification;
use Illuminate\Support\Facades\Log;
use Throwable;

class NotificationService
{
    /** Store an in-app notification and try to email it. Delivery failures are logged, never hidden. */
    public function send(User $user, string $title, string $body, ?string $url = null, bool $email = true): void
    {
        try {
            $user->notify(new PlatformNotification($title, $body, $url, $email));
        } catch (Throwable $e) {
            Log::warning('Notification failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
        }
    }
}
