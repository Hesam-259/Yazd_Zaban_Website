<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommunityReply extends Model
{
    protected $fillable = ['post_id', 'user_id', 'parent_id', 'body', 'is_answer', 'status'];

    protected function casts(): array
    {
        return ['is_answer' => 'boolean'];
    }

    public function post()
    {
        return $this->belongsTo(CommunityPost::class, 'post_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
