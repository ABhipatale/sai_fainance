<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StaffLocation extends Model
{
    protected $guarded = [];
    protected $casts = ['recorded_at' => 'datetime', 'lat' => 'float', 'lng' => 'float'];
}
