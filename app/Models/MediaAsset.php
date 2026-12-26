<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MediaAsset extends Model
{
    protected $fillable = ['user_id', 'disk', 'path', 'original_name', 'filename', 'mime_type', 'size', 'alt_text', 'title'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
