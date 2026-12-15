<?php

namespace App\Services;

use App\Models\BoardStroke;
use App\Models\Participant;
use App\Models\Room;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Tableau blanc partagé. Les traits passent par la signalisation habituelle (message « board » envoyé avec
 * les échanges réguliers) : chaque message est vérifié ici, gardé en base pour les nouveaux arrivants,
 * puis rediffusé sous une forme refaite par le serveur (jamais le texte brut du navigateur).
 *
 * Messages : {op: add, strokes: [...]}, {op: undo, id}, {op: clear} (organisateur), {op: open}.
 * Un trait est envoyé par morceaux (part 0, 1, 2…) pendant qu'on dessine ; coordonnées entières de 0 à 10000,
 * relatives au tableau (même dessin quelle que soit la taille de l'écran) ; épaisseur en millièmes de largeur.
 */
class Whiteboard
{
    public const SCALE = 10000;

    /** Couleurs ZUKO (bleu, jaune, rouge) et noir. */
    public const COLORS = ['#003366', '#ffc700', '#d93025', '#111111'];

    public const KINDS = ['pen', 'eraser', 'text'];

    public const MAX_WIDTH = 60;

    /** Valeurs (x, y, x, y…) au plus par morceau : 200 points. */
    public const MAX_VALUES_PER_PART = 400;

    public const MAX_PARTS_PER_MESSAGE = 20;

    /** Messages « board » acceptés au plus par échange d'un navigateur. */
    public const MAX_MESSAGES_PER_SYNC = 10;

    /** Plafonds par salle : morceaux de traits et valeurs (environ 2 Mo en base au pire). */
    public const MAX_PARTS = 3000;

    public const MAX_VALUES = 300000;

    public const TEXT_MAX = 200;

    /** Morceaux acceptés par minute et par participant. */
    public const PARTS_PER_MINUTE = 600;

    /** « X a ouvert le tableau blanc » : une fois toutes les 20 secondes par participant au plus. */
    public const OPEN_EVERY_SECONDS = 20;

    /** Traits gardés au plus ce nombre d'heures (réunion jamais terminée, planificateur arrêté…). */
    public const KEEP_HOURS = 12;

    private int $messages = 0;

    /** Morceaux refusés pendant cet échange, et pourquoi (renvoyé au navigateur dans la réponse). */
    private array $refused = [];

    private ?string $reason = null;

    /**
     * Message « board » reçu d'un participant entré dans la réunion : appliqué puis rendu sous la forme
     * diffusée aux autres, ou null (refusé, ou rien à diffuser).
     */
    public function accept(Room $room, Participant $me, string $payload): ?string
    {
        $data = strlen($payload) <= 65000 ? json_decode($payload, true) : null;
        if (! is_array($data) || ! is_string($data['op'] ?? null)) {
            return $this->refuse([], 'invalid');
        }
        if (++$this->messages > self::MAX_MESSAGES_PER_SYNC) {
            return $this->refuse($this->ids($data), 'rate');
        }

        return match ($data['op']) {
            'add' => $this->add($room, $me, $data),
            'undo' => $this->undo($room, $me, $data),
            'clear' => $this->clear($room, $me),
            'open' => $this->open($me),
            default => $this->refuse([], 'invalid'),
        };
    }

    /** @return array{refused: list<string>, reason: string}|null */
    public function report(): ?array
    {
        return $this->reason === null ? null : ['refused' => array_values(array_unique($this->refused)), 'reason' => $this->reason];
    }

    /**
     * Dessin actuel, pour qui arrive ou ouvre le tableau. « after » : dernier message lu avant le dessin ;
     * le navigateur ignore les messages « board » de numéro inférieur ou égal (déjà compris dans le dessin).
     *
     * @return array{after: int, strokes: list<array>, limits: array{parts: int, values: int}}
     */
    public function snapshot(Room $room): array
    {
        $after = (int) $room->signals()->max('id');
        $strokes = BoardStroke::query()->where('room_id', $room->id)->orderBy('id')
            ->get(['stroke_key', 'part', 'kind', 'color', 'width', 'points', 'text']);

        return [
            'after' => $after,
            'strokes' => $strokes->map->toPublic()->all(),
            'limits' => ['parts' => self::MAX_PARTS, 'values' => self::MAX_VALUES],
        ];
    }

    /** Fin de la réunion : le tableau est effacé. */
    public function clearRoom(Room $room): int
    {
        return BoardStroke::query()->where('room_id', $room->id)->delete();
    }

    /** Traits trop anciens (réunion restée ouverte, planificateur arrêté) : effacés. */
    public function purgeExpired(): int
    {
        return BoardStroke::query()->where('created_at', '<', now()->subHours(self::KEEP_HOURS))->delete();
    }

    private function add(Room $room, Participant $me, array $data): ?string
    {
        $strokes = $data['strokes'] ?? null;
        if (! is_array($strokes) || ! array_is_list($strokes) || $strokes === [] || count($strokes) > self::MAX_PARTS_PER_MESSAGE) {
            return $this->refuse($this->ids($data), 'invalid');
        }

        $clean = [];
        foreach ($strokes as $stroke) {
            $part = is_array($stroke) ? $this->stroke($stroke) : null;
            if ($part === null) {
                return $this->refuse($this->ids($data), 'invalid');
            }
            $clean[] = $part;
        }

        $key = 'board:'.$me->id;
        if (RateLimiter::attempts($key) + count($clean) > self::PARTS_PER_MINUTE) {
            return $this->refuse(array_column($clean, 'id'), 'rate');
        }
        RateLimiter::increment($key, 60, count($clean));

        $used = BoardStroke::query()->where('room_id', $room->id)
            ->selectRaw('count(*) as parts, coalesce(sum(point_count), 0) as vals')->first();
        $values = array_sum(array_map(fn ($s) => count($s['points']), $clean));
        if ((int) $used->parts + count($clean) > self::MAX_PARTS || (int) $used->vals + $values > self::MAX_VALUES) {
            return $this->refuse(array_column($clean, 'id'), 'full');
        }

        $now = now();
        $inserted = BoardStroke::query()->insertOrIgnore(array_map(fn ($s) => [
            'room_id' => $room->id,
            'participant_id' => $me->id,
            'stroke_key' => $s['id'],
            'part' => $s['part'],
            'kind' => $s['kind'],
            'color' => $s['color'] ?? null,
            'width' => $s['width'],
            'points' => json_encode($s['points']),
            'point_count' => count($s['points']),
            'text' => $s['text'] ?? null,
            'created_at' => $now,
        ], $clean));

        // Déjà reçu (échange renvoyé après une coupure) : rien de nouveau à diffuser.
        return $inserted === 0 ? null : $this->encode(['op' => 'add', 'strokes' => $clean]);
    }

    /** Un morceau de trait vérifié et refait, ou null s'il ne respecte pas le format. */
    private function stroke(array $s): ?array
    {
        $id = $s['id'] ?? null;
        $part = $s['part'] ?? 0;
        $kind = $s['kind'] ?? null;
        $width = $s['width'] ?? null;
        $points = $s['points'] ?? null;
        if (! $this->validId($id) || ! is_int($part) || $part < 0 || $part > 2000 || ! in_array($kind, self::KINDS, true)
            || ! is_int($width) || $width < 1 || $width > self::MAX_WIDTH || ! is_array($points) || ! array_is_list($points)) {
            return null;
        }
        $n = count($points);
        if ($n < 2 || $n % 2 !== 0 || $n > self::MAX_VALUES_PER_PART || ($kind === 'text' && $n !== 2)) {
            return null;
        }
        foreach ($points as $v) {
            if (! is_int($v) || $v < 0 || $v > self::SCALE) {
                return null;
            }
        }

        $clean = ['id' => $id, 'part' => $part, 'kind' => $kind, 'width' => $width, 'points' => $points];
        if ($kind !== 'eraser') {
            $color = is_string($s['color'] ?? null) ? strtolower($s['color']) : null;
            if (! in_array($color, self::COLORS, true)) {
                return null;
            }
            $clean['color'] = $color;
        }
        if ($kind === 'text') {
            $text = is_string($s['text'] ?? null) ? trim(preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $s['text']) ?? '') : '';
            if ($text === '' || mb_strlen($text) > self::TEXT_MAX) {
                return null;
            }
            $clean['text'] = $text;
        }

        return $clean;
    }

    /** Annuler son dernier trait : seulement les siens. */
    private function undo(Room $room, Participant $me, array $data): ?string
    {
        $id = $data['id'] ?? null;
        if (! $this->validId($id)) {
            return $this->refuse([], 'invalid');
        }
        $deleted = BoardStroke::query()->where('room_id', $room->id)->where('participant_id', $me->id)->where('stroke_key', $id)->delete();

        return $deleted === 0 ? null : $this->encode(['op' => 'undo', 'id' => $id]);
    }

    /** « Tout effacer » : organisateur ou co-organisateur seulement. */
    private function clear(Room $room, Participant $me): ?string
    {
        if (! $me->isOrganizer()) {
            return $this->refuse([], 'forbidden');
        }
        $this->clearRoom($room);

        return $this->encode(['op' => 'clear']);
    }

    private function open(Participant $me): ?string
    {
        $key = 'board-open:'.$me->id;
        if (RateLimiter::tooManyAttempts($key, 1)) {
            return null;
        }
        RateLimiter::hit($key, self::OPEN_EVERY_SECONDS);

        return $this->encode(['op' => 'open']);
    }

    private function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9_-]{6,24}$/', $id) === 1;
    }

    /** Identifiants lisibles d'un message refusé (pour que le navigateur retire ces traits chez lui). */
    private function ids(array $data): array
    {
        return array_values(array_filter(array_map(fn ($s) => is_array($s) && $this->validId($s['id'] ?? null) ? $s['id'] : null,
            is_array($data['strokes'] ?? null) ? array_slice($data['strokes'], 0, self::MAX_PARTS_PER_MESSAGE) : [])));
    }

    private function refuse(array $ids, string $reason): null
    {
        array_push($this->refused, ...$ids);
        // La raison la plus utile à expliquer l'emporte : tableau plein, puis trop rapide, puis le reste.
        $rank = ['full' => 3, 'rate' => 2, 'forbidden' => 1, 'invalid' => 0];
        if ($this->reason === null || $rank[$reason] > $rank[$this->reason]) {
            $this->reason = $reason;
        }

        return null;
    }

    private function encode(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
