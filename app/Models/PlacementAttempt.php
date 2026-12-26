<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlacementAttempt extends Model
{
    protected $fillable = ['user_id', 'score', 'max_score', 'recommended_level', 'answers', 'ip_address'];

    protected function casts(): array
    {
        return ['answers' => 'array'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
