<?php

namespace App\Services;

use App\Models\OutboxEvent;
use App\Models\Participant;
use App\Models\Room;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Évènements envoyés à ZUKO (contrat, § 2) : POST {events_url}, jeton Bearer ZUKOMEET_API_TOKEN,
 * en-tête X-ZukoMeet-Event-Id (ZUKO ignore un identifiant déjà reçu).
 *
 * Chaque évènement est d'abord rangé dans outbox_events, puis envoyé tout de suite (délai 3 s).
 * Échec : renvoyé par le planificateur (zukomeet:evenements, chaque minute), 10 essais au plus,
 * délai croissant. Seules les salles dont external_ref commence par « zuko- » envoient des évènements.
 */
class ZukoEvents
{
    public const MAX_ATTEMPTS = 10;

    /** Minutes avant le nouvel essai, selon le nombre d'essais déjà faits. */
    private const DELAYS = [1 => 1, 2 => 2, 3 => 5, 4 => 10, 5 => 20, 6 => 30, 7 => 60, 8 => 120, 9 => 240];

    public const NOTES_MAX = 20000;

    public const TRANSCRIPT_MAX = 200000;

    public function participantWaiting(Participant $participant): ?OutboxEvent
    {
        return $this->emit($participant->room, 'participant.waiting', $participant);
    }

    public function participantJoined(Participant $participant): ?OutboxEvent
    {
        return $this->emit($participant->room, 'participant.joined', $participant);
    }

    /** Départ, refus, retrait ou présence expirée : une seule fois par passage dans la salle. */
    public function participantLeft(Participant $participant): ?OutboxEvent
    {
        if ($participant->left_event_at !== null) {
            return null;
        }
        $participant->forceFill(['left_event_at' => now()])->save();

        return $this->emit($participant->room, 'participant.left', $participant, ['seconds' => $participant->secondsInMeeting()]);
    }

    /** @param  array{started_at: string, ended_at: string, duration_seconds: int, participants: list<array<string, mixed>>, guests_joined: int}  $summary */
    public function roomEnded(Room $room, array $summary): ?OutboxEvent
    {
        return $this->emit($room, 'room.ended', null, $summary);
    }

    /** Note de satisfaction d'un invité (contrat § 9) : commentaire absent s'il est vide. */
    public function feedbackSubmitted(Participant $participant, int $rating, ?string $comment): ?OutboxEvent
    {
        $data = ['rating' => $rating];
        if ($comment !== null && $comment !== '') {
            $data['comment'] = mb_substr($comment, 0, 500);
        }
        $data['participant'] = ['id' => $participant->id, 'name' => $participant->name];

        return $this->emit($participant->room, 'feedback.submitted', $participant, $data);
    }

    public function notesSaved(Room $room, string $notes, string $author): ?OutboxEvent
    {
        return $this->emit($room, 'notes.saved', null, ['notes' => mb_substr($notes, 0, self::NOTES_MAX), 'author' => $author]);
    }

    /**
     * Compte rendu des sous-titres (contrat § 2, « transcript.saved ») : seulement les lignes des participants
     * qui ont accepté. Champs ajoutés en v3, sans rien retirer : segments[].zuko_user_id, truncated, et ce que
     * l'appelant passe dans $extra (source, consented, declined).
     *
     * @param  list<array{at: string, speaker: string, role: string, text: string, zuko_user_id?: ?int}>  $segments
     */
    public function transcriptSaved(Room $room, string $language, array $segments, array $extra = []): ?OutboxEvent
    {
        $kept = [];
        $length = 0;
        $truncated = false;
        foreach ($segments as $segment) {
            $text = (string) ($segment['text'] ?? '');
            $length += mb_strlen($text) + mb_strlen((string) ($segment['speaker'] ?? ''));
            if ($length > self::TRANSCRIPT_MAX) {
                $truncated = true;
                break;
            }
            $kept[] = [
                'at' => (string) ($segment['at'] ?? ''),
                'speaker' => (string) ($segment['speaker'] ?? ''),
                'role' => (string) ($segment['role'] ?? 'guest'),
                'text' => $text,
                'zuko_user_id' => isset($segment['zuko_user_id']) ? (int) $segment['zuko_user_id'] : null,
            ];
        }

        return $this->emit($room, 'transcript.saved', null, ['language' => $language, 'segments' => $kept, 'truncated' => $truncated] + $extra);
    }

    /** Copie du compte rendu dans la file d'envoi : texte effacé (après réception par ZUKO, ou après 7 jours). */
    public static function redactTranscript(OutboxEvent $row): void
    {
        $body = $row->body();
        if (($body['event'] ?? null) !== 'transcript.saved') {
            return;
        }
        $body['data']['segments'] = [];
        $body['data']['consented'] = [];
        $body['data']['redacted'] = true;
        $row->forceFill(['payload' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)])->save();
    }

    /** Range l'évènement puis tente l'envoi. Rien pour une salle qui n'est pas liée à ZUKO. */
    public function emit(Room $room, string $event, ?Participant $participant = null, array $data = []): ?OutboxEvent
    {
        if (! $room->sendsEvents()) {
            return null;
        }

        $uuid = (string) Str::uuid();
        $payload = [
            'id' => $uuid,
            'event' => $event,
            'at' => now()->toIso8601String(),
            'room' => [
                'code' => $room->code,
                'external_ref' => $room->external_ref,
                'kind' => $room->kind ?? null,
                'host_zuko_user_id' => $room->host_zuko_user_id === null ? null : (int) $room->host_zuko_user_id,
            ],
            'participant' => $participant === null ? null : [
                'id' => $participant->id,
                'name' => $participant->name,
                'role' => $participant->role,
                'zuko_user_id' => $participant->zuko_user_id === null ? null : (int) $participant->zuko_user_id,
            ],
            'data' => $data === [] ? new \stdClass : $data,
        ];

        $row = OutboxEvent::query()->create([
            'uuid' => $uuid,
            'room_id' => $room->id,
            'event' => $event,
            'url' => $room->eventsUrl(),
            // Gardé tel quel en JSON : « data »: {} doit rester un objet à chaque nouvel essai.
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'next_attempt_at' => now(),
        ]);
        $this->deliver($row);

        return $row;
    }

    /** Un essai d'envoi. Réussi seulement sur 2xx avec {"ok": true}. */
    public function deliver(OutboxEvent $row): bool
    {
        $token = (string) config('zukomeet.zuko.api_token');
        $error = null;

        if (strlen($token) < 32) {
            $error = 'ZUKOMEET_API_TOKEN absent ou trop court.';
        } else {
            try {
                $response = Http::timeout(3)->connectTimeout(3)->acceptJson()->withToken($token)
                    ->withHeaders(['X-ZukoMeet-Event-Id' => $row->uuid])
                    ->withBody($row->payload, 'application/json')->post($row->url);
                if ($response->successful() && $response->json('ok') === true) {
                    $row->forceFill(['sent_at' => now(), 'attempts' => $row->attempts + 1, 'last_error' => null])->save();
                    // Reçu par ZUKO : le texte des sous-titres ne reste pas dans ZUKO Meet.
                    if ($row->event === 'transcript.saved') {
                        self::redactTranscript($row);
                    }

                    return true;
                }
                $error = 'Réponse '.$response->status().' : '.Str::limit(trim($response->body()), 300);
            } catch (Throwable $e) {
                $error = Str::limit($e->getMessage(), 300);
            }
        }

        $attempts = $row->attempts + 1;
        $failed = $attempts >= self::MAX_ATTEMPTS;
        $row->forceFill([
            'attempts' => $attempts,
            'last_error' => Str::limit($error, 480),
            'next_attempt_at' => $failed ? null : now()->addMinutes(self::DELAYS[$attempts] ?? 240),
            'failed_at' => $failed ? now() : null,
        ])->save();

        if ($failed) {
            Log::error('ZUKO Meet → ZUKO : évènement abandonné après '.self::MAX_ATTEMPTS.' essais', ['event' => $row->event, 'id' => $row->uuid, 'error' => $error]);
        } else {
            Log::warning('ZUKO Meet → ZUKO : évènement non remis, nouvel essai prévu', ['event' => $row->event, 'id' => $row->uuid, 'attempt' => $attempts, 'error' => $error]);
        }

        return false;
    }

    /** Renvoie les évènements dont l'heure est venue (planificateur). @return array{sent: int, failed: int} */
    public function retryDue(int $limit = 50): array
    {
        $sent = $failed = 0;
        $rows = OutboxEvent::query()->pending()->where('next_attempt_at', '<=', now())->orderBy('id')->limit($limit)->get();
        foreach ($rows as $row) {
            $this->deliver($row) ? $sent++ : $failed++;
        }

        return ['sent' => $sent, 'failed' => $failed];
    }
}
