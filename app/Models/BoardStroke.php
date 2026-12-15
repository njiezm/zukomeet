<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Morceau de trait du tableau blanc (crayon, gomme ou texte), coordonnées 0 à 10000. */
class BoardStroke extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['room_id', 'participant_id', 'stroke_key', 'part', 'kind', 'color', 'width', 'points', 'point_count', 'text'];

    protected function casts(): array
    {
        return ['points' => 'array', 'part' => 'integer', 'width' => 'integer', 'point_count' => 'integer'];
    }

    /** Ce que reçoivent les navigateurs (même forme que dans les messages « board »). */
    public function toPublic(): array
    {
        return array_filter([
            'id' => $this->stroke_key,
            'part' => $this->part,
            'kind' => $this->kind,
            'color' => $this->color,
            'width' => $this->width,
            'points' => array_map('intval', (array) $this->points),
            'text' => $this->text,
        ], fn ($v) => $v !== null);
    }
}
