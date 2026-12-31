<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Order extends Model
{
    protected $fillable = [
        'user_id', 'coupon_id', 'orderable_type', 'orderable_id', 'description', 'amount',
        'discount_amount', 'total_amount', 'status', 'authority', 'reference', 'paid_at', 'expires_at',
    ];

    protected function casts(): array
    {
        return ['paid_at' => 'datetime', 'expires_at' => 'datetime', 'amount' => 'integer', 'discount_amount' => 'integer', 'total_amount' => 'integer'];
    }

    public const STATUSES = ['pending', 'paid', 'failed', 'cancelled', 'expired', 'partially_refunded', 'refunded'];

    public function isRefunded(): bool
    {
        return in_array($this->status, ['refunded', 'partially_refunded'], true);
    }

    public function refundableAmount(): int
    {
        // Reserve money for processed refunds and for outstanding requests that can still
        // become payable. Inside a transaction use a locking current read so MySQL
        // REPEATABLE READ snapshots cannot hide a refund committed by a concurrent worker.
        $query = $this->refunds()
            ->whereIn('status', ['requested', 'approved', 'processing', 'processed'])
            ->orderBy('id');
        if (DB::transactionLevel() > 0) {
            $query->lockForUpdate();
        }
        $allocated = (int) $query->pluck('amount')->sum();

        return max(0, (int) $this->total_amount - $allocated);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function coupon()
    {
        return $this->belongsTo(Coupon::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function refunds()
    {
        return $this->hasMany(Refund::class);
    }

    public function orderable()
    {
        return $this->morphTo();
    }
}
