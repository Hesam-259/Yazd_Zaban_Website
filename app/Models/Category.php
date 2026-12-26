<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Category extends Model
{
    protected $fillable = ['type', 'name_fa', 'name_en', 'slug'];

    public function courses()
    {
        return $this->hasMany(Course::class);
    }

    public function name(): string
    {
        return app()->getLocale() === 'fa' ? $this->name_fa : $this->name_en;
    }
}
