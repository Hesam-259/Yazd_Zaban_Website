<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;

class AuditService
{
    public static function log(string $action, ?Model $target = null, array $metadata = []): void
    {
        $safe = collect($metadata)->except(['password', 'otp', 'code', 'secret', 'api_key', 'merchant_id', 'token'])->all();

        AuditLog::create([
            'user_id' => auth()->id(),
            'action' => $action,
            'target_type' => $target ? $target::class : null,
            'target_id' => $target?->getKey(),
            'metadata' => $safe ?: null,
            'ip_address' => request()->ip(),
            'created_at' => now(),
        ]);
    }
}
