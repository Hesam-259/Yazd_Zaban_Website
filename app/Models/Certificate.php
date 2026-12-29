<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Certificate extends Model
{
    protected $fillable = ['user_id', 'course_id', 'cycle_id', 'code', 'issued_at', 'revoked_at', 'revocation_reason'];

    protected function casts(): array
    {
        return ['issued_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    public function cycle()
    {
        return $this->belongsTo(EnrollmentCycle::class, 'cycle_id');
    }

    public function isValid(): bool
    {
        return $this->revoked_at === null;
    }
}
