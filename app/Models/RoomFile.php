<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Fichier envoyé pendant une réunion (voir App\Services\RoomFiles). */
class RoomFile extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['public_id', 'room_id', 'participant_id', 'uploader', 'name', 'path', 'size', 'mime'];

    protected function casts(): array
    {
        return ['size' => 'integer'];
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    /** Ce que voient les participants (jamais le chemin sur le disque). */
    public function toPublic(?Participant $viewer = null): array
    {
        return [
            'id' => $this->public_id,
            'name' => $this->name,
            'size' => $this->size,
            'by' => $this->uploader,
            'at' => $this->created_at?->toIso8601String(),
            'mine' => $viewer !== null && $viewer->id === $this->participant_id,
        ];
    }
}
