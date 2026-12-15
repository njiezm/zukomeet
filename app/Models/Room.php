<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Room extends Model
{
    protected $fillable = ['code', 'title', 'host_zuko_user_id', 'host_name', 'lobby', 'max_participants', 'starts_at', 'external_ref', 'created_via', 'last_activity_at', 'session_started_at'];

    protected function casts(): array
    {
        return ['lobby' => 'boolean', 'starts_at' => 'datetime', 'last_activity_at' => 'datetime', 'session_started_at' => 'datetime'];
    }

    public function getRouteKeyName(): string
    {
        return 'code';
    }

    /** Code de salle lisible et difficile à deviner : « abc-defg-hij » (26^10 possibilités). */
    public static function newCode(): string
    {
        do {
            $letters = '';
            for ($i = 0; $i < 10; $i++) {
                $letters .= chr(random_int(97, 122));
            }
            $code = substr($letters, 0, 3).'-'.substr($letters, 3, 4).'-'.substr($letters, 7, 3);
        } while (static::query()->where('code', $code)->exists());

        return $code;
    }

    public static function open(array $attributes): self
    {
        return static::query()->create(['code' => static::newCode(), 'last_activity_at' => now()] + $attributes);
    }

    public function participants(): HasMany
    {
        return $this->hasMany(Participant::class);
    }

    public function signals(): HasMany
    {
        return $this->hasMany(Signal::class);
    }

    public function capacity(): int
    {
        return max(2, min(12, (int) ($this->max_participants ?: config('zukomeet.max_participants'))));
    }

    /** Participants présents : entrés et vus récemment. */
    public function present()
    {
        return $this->participants()->where('status', Participant::ADMITTED)
            ->where('last_seen_at', '>=', now()->subSeconds((int) config('zukomeet.presence_seconds')));
    }

    public function isFull(): bool
    {
        return $this->present()->count() >= $this->capacity();
    }

    public function isHostedBy(?array $user): bool
    {
        return $user !== null && $this->host_zuko_user_id !== null && (int) $user['uid'] === (int) $this->host_zuko_user_id;
    }

    public function url(): string
    {
        return url('/'.$this->code);
    }

    public function label(): string
    {
        return $this->title ?: 'Réunion '.$this->code;
    }

    /** Seules les salles créées par ZUKO (external_ref « zuko-… ») envoient des évènements. */
    public function sendsEvents(): bool
    {
        return str_starts_with((string) $this->external_ref, 'zuko-');
    }

    public function eventsUrl(): string
    {
        return $this->getAttribute('events_url') ?: config('zukomeet.zuko.url').'/api/zukomeet/v1/events';
    }

    public static function looksLikeCode(string $value): bool
    {
        return (bool) preg_match('/^[a-z]{3}-[a-z]{4}-[a-z]{3}$/', Str::lower(trim($value)));
    }
}
