<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PollVote extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['poll_id', 'participant_id', 'choice'];
}
