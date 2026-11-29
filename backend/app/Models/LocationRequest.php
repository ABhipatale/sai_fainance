<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LocationRequest extends Model
{
    protected $guarded = [];
    protected $hidden = ['token_hash'];
    protected $casts = ['expires_at' => 'datetime', 'responded_at' => 'datetime', 'lat' => 'float', 'lng' => 'float'];

    public function customer() { return $this->belongsTo(Customer::class); }
    public function requester() { return $this->belongsTo(User::class, 'requested_by'); }

    /** pending | shared | declined | expired */
    public function state(): string
    {
        return $this->status === 'pending' && $this->expires_at->isPast() ? 'expired' : $this->status;
    }
}
