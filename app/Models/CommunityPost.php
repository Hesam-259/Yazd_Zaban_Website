<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommunityPost extends Model
{
    protected $fillable = ['user_id', 'category', 'title', 'slug', 'body', 'type', 'status', 'replies_count'];

    public const CATEGORIES = ['grammar', 'vocabulary', 'speaking', 'writing', 'exams', 'general'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function replies()
    {
        return $this->hasMany(CommunityReply::class, 'post_id')->oldest();
    }

    public function visibleReplies()
    {
        return $this->replies()->where('status', 'published');
    }

    public function scopePublished($q)
    {
        return $q->where('status', 'published');
    }

    /** Recalculate the visible reply counter from the source rows. */
    public function syncRepliesCount(): int
    {
        $count = $this->replies()->where('status', 'published')->count();
        $this->forceFill(['replies_count' => $count])->saveQuietly();

        return $count;
    }
}
