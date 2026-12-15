<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Ligne de sous-titres d'un participant qui a accepté la transcription (voir App\Services\MeetingTranscript). */
class TranscriptLine extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['room_id', 'participant_id', 'speaker', 'role', 'zuko_user_id', 'text', 'spoken_at'];

    protected function casts(): array
    {
        return ['spoken_at' => 'datetime'];
    }
}
