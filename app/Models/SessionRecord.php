<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SessionRecord extends Model
{
    protected $fillable = [
        'discussion_session_id', 'user_id', 'teacher_id', 'attendance', 'summary', 'public_feedback',
        'common_mistakes', 'follow_up_exercise_id', 'private_notes',
    ];

    public function session()
    {
        return $this->belongsTo(DiscussionSession::class, 'discussion_session_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function followUpExercise()
    {
        return $this->belongsTo(Exercise::class, 'follow_up_exercise_id');
    }
}
