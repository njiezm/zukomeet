<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Participant extends Model
{
    public const WAITING = 'waiting';
    public const ADMITTED = 'admitted';
    public const REFUSED = 'refused';
    public const LEFT = 'left';

    // Réunion terminée pour tous par l'organisateur.
    public const ENDED = 'ended';

    protected $fillable = ['room_id', 'public_id', 'token_hash', 'name', 'role', 'status', 'audio_only', 'media', 'last_seen_at', 'admitted_at', 'left_at', 'zuko_user_id', 'left_event_at', 'captions_consent', 'captions_consent_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['audio_only' => 'boolean', 'media' => 'array', 'last_seen_at' => 'datetime', 'admitted_at' => 'datetime', 'left_at' => 'datetime', 'left_event_at' => 'datetime', 'captions_consent' => 'boolean', 'captions_consent_at' => 'datetime'];
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    /**
     * @param  bool|string|null  $role  « host », « cohost », null ou « guest » (true : « host »)
     * @return array{0: self, 1: string} le participant et son jeton secret (montré une seule fois)
     */
    public static function enter(Room $room, string $name, bool|string|null $role, bool $audioOnly): array
    {
        $role = $role === true ? 'host' : (in_array($role, ['host', 'cohost'], true) ? $role : 'guest');
        $token = Str::random(48);
        // Organisateur et co-organisateurs entrent sans attendre ; les invités attendent si la salle d'attente est active.
        $waiting = $role === 'guest' && $room->hasLobby();
        $participant = static::query()->create([
            'room_id' => $room->id,
            'public_id' => (string) Str::uuid(),
            'token_hash' => hash('sha256', $token),
            'name' => $name,
            'role' => $role,
            'status' => $waiting ? self::WAITING : self::ADMITTED,
            'audio_only' => $audioOnly,
            'last_seen_at' => now(),
            'admitted_at' => $waiting ? null : now(),
        ]);

        return [$participant, $token];
    }

    /** Organisateur ou co-organisateur : faire entrer, refuser, retirer, couper un micro, notes. */
    public function isOrganizer(): bool
    {
        return in_array($this->role, ['host', 'cohost'], true);
    }

    public function isPresent(): bool
    {
        return $this->status === self::ADMITTED && $this->last_seen_at !== null
            && $this->last_seen_at->gte(now()->subSeconds((int) config('zukomeet.presence_seconds')));
    }

    /** @return array{audio: bool, video: bool, screen: bool, hand: bool} */
    public function mediaState(): array
    {
        $media = (array) $this->media;

        return [
            'audio' => (bool) ($media['audio'] ?? true),
            'video' => (bool) ($media['video'] ?? ! $this->audio_only),
            'screen' => (bool) ($media['screen'] ?? false),
            'hand' => (bool) ($media['hand'] ?? false),
        ];
    }

    /** Temps passé dans la réunion depuis l'entrée (0 pour qui est resté en salle d'attente). */
    public function secondsInMeeting(): int
    {
        if ($this->admitted_at === null) {
            return 0;
        }
        $end = $this->left_at ?? $this->last_seen_at ?? now();

        return max(0, (int) $this->admitted_at->diffInSeconds($end, false));
    }

    /** Ce que les autres navigateurs voient de ce participant. */
    public function toPublic(): array
    {
        return [
            'id' => $this->public_id,
            'name' => $this->name,
            'role' => $this->role,
            'status' => $this->status,
            'audio_only' => $this->audio_only,
            'media' => $this->mediaState(),
            // Sous-titres : true = sa voix est transcrite (accord donné), false = refus, null = pas répondu.
            'captions' => $this->captions_consent,
        ];
    }
}
