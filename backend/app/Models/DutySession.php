<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DutySession extends Model
{
    protected $guarded = [];
    protected $casts = ['started_at' => 'datetime', 'ended_at' => 'datetime'];

    public function user() { return $this->belongsTo(User::class); }
}
