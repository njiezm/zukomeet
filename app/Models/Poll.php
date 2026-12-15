<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Sondage rapide d'une réunion : question, 2 à 5 réponses, un vote par participant. */
class Poll extends Model
{
    public const MIN_OPTIONS = 2;

    public const MAX_OPTIONS = 5;

    protected $fillable = ['room_id', 'participant_id', 'author', 'question', 'options', 'closed_at'];

    protected function casts(): array
    {
        return ['options' => 'array', 'closed_at' => 'datetime'];
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function votes(): HasMany
    {
        return $this->hasMany(PollVote::class);
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }

    /**
     * Ce que voient les participants : décompte par réponse, jamais qui a voté quoi.
     *
     * @return array{id: int, question: string, author: string, closed: bool, total: int, options: list<array{label: string, votes: int}>}
     */
    public function toPublic(): array
    {
        $counts = $this->votes()->selectRaw('choice, count(*) as n')->groupBy('choice')->pluck('n', 'choice');
        $options = [];
        foreach (array_values((array) $this->options) as $i => $label) {
            $options[] = ['label' => (string) $label, 'votes' => (int) ($counts[$i] ?? 0)];
        }

        return [
            'id' => $this->id,
            'question' => $this->question,
            'author' => $this->author,
            'closed' => ! $this->isOpen(),
            'total' => array_sum(array_column($options, 'votes')),
            'options' => $options,
        ];
    }
}
