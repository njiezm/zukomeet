<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Room extends Model
{
    protected $fillable = ['code', 'title', 'host_zuko_user_id', 'host_name', 'lobby', 'max_participants', 'starts_at', 'external_ref', 'created_via', 'last_activity_at', 'session_started_at', 'slug', 'kind', 'cohost_zuko_user_ids', 'actions', 'events_url', 'notes', 'notes_author', 'notes_updated_at', 'notes_sent_hash', 'captions_enabled'];

    protected function casts(): array
    {
        return ['lobby' => 'boolean', 'starts_at' => 'datetime', 'last_activity_at' => 'datetime', 'session_started_at' => 'datetime', 'cohost_zuko_user_ids' => 'array', 'actions' => 'array', 'notes_updated_at' => 'datetime', 'captions_enabled' => 'boolean', 'recording_started_at' => 'datetime'];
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

    public function polls(): HasMany
    {
        return $this->hasMany(Poll::class);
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

    /** Rôle d'une personne connectée depuis ZUKO : « host », « cohost » (équipe), ou null (invité). */
    public function roleFor(?array $user): ?string
    {
        if ($this->isHostedBy($user)) {
            return 'host';
        }
        $cohosts = array_map('intval', (array) $this->cohost_zuko_user_ids);

        return $user !== null && in_array((int) $user['uid'], $cohosts, true) ? 'cohost' : null;
    }

    /** Salle personnelle (lien permanent, parfois public) : la salle d'attente est toujours active. */
    public function isPersonal(): bool
    {
        return $this->slug !== null || $this->kind === 'personal';
    }

    /** Salle d'attente effective : toujours dans une salle personnelle, quoi que dise l'API. */
    public function hasLobby(): bool
    {
        return $this->isPersonal() || $this->lobby;
    }

    /** Liens de l'organisateur, nettoyés : [{label, url, icon, push}]. */
    public function organizerActions(): array
    {
        return array_values(array_map(fn ($a) => [
            'label' => (string) $a['label'],
            'url' => (string) $a['url'],
            'icon' => preg_match('/^[a-z0-9-]{1,40}$/', (string) ($a['icon'] ?? '')) ? $a['icon'] : 'arrow-up-right-from-square',
            'push' => (bool) ($a['push'] ?? false),
        ], array_filter((array) $this->actions, fn ($a) => is_array($a) && isset($a['label'], $a['url']))));
    }

    public function url(): string
    {
        return $this->slug !== null ? url('/p/'.$this->slug) : url('/'.$this->code);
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

    /** Mots réservés : jamais une salle personnelle (contrat, § 1). */
    public const RESERVED_SLUGS = ['api', 'p', 'test', 'connexion', 'deconnexion', 'reunions', 'rejoindre', 'hors-ligne', 'sante', 'admin'];

    public const SLUG_PATTERN = '/^[a-z0-9](?:[a-z0-9-]{1,38}[a-z0-9])$/';

    /**
     * Salle désignée par un code (« abc-defg-hij »), « p/{slug} », ou un lien complet collé contenant l'un des deux.
     */
    public static function findByReference(string $value): ?self
    {
        $value = Str::lower(trim($value));
        if (preg_match('~(?:^|/)p/([a-z0-9][a-z0-9-]{1,38}[a-z0-9])(?:[/?#]|$)~', $value, $m)) {
            return static::query()->where('slug', $m[1])->first();
        }
        if (preg_match('~([a-z]{3}-[a-z]{4}-[a-z]{3})~', $value, $m)) {
            return static::query()->where('code', $m[1])->first();
        }

        return null;
    }

    public static function looksLikeCode(string $value): bool
    {
        return (bool) preg_match('/^[a-z]{3}-[a-z]{4}-[a-z]{3}$/', Str::lower(trim($value)));
    }
}
