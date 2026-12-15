<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SystemHeartbeat extends Model
{
    protected $fillable = ['name', 'beat_at', 'data'];

    protected function casts(): array
    {
        return ['beat_at' => 'immutable_datetime', 'data' => 'array'];
    }
}
