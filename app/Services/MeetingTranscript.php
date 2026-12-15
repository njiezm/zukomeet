<?php

namespace App\Services;

use App\Models\OutboxEvent;
use App\Models\Participant;
use App\Models\Room;
use App\Models\TranscriptLine;

/**
 * Sous-titres et compte rendu : chaque navigateur transcrit seulement son propre micro (Web Speech API),
 * après l'accord explicite de son participant. Les lignes finales passent par la signalisation (sous-titres
 * en direct) et, pour les salles liées à ZUKO, sont gardées ici jusqu'à la fin de la réunion, puis envoyées
 * à ZUKO (« transcript.saved ») et effacées. Le texte ne reste jamais plus de 7 jours dans ZUKO Meet : lignes
 * non envoyées et copies dans la file d'envoi sont effacées après ce délai, ou dès que ZUKO a bien reçu.
 * Aucun résumé ici : ZUKO s'en charge.
 */
class MeetingTranscript
{
    public const LINE_MAX = 500;

    public const KEEP_DAYS = 7;

    public function __construct(private readonly ZukoEvents $events) {}

    /** L'organisateur active ou coupe. Couper remet les accords à zéro : une nouvelle activation redemande à chacun. */
    public function setEnabled(Room $room, bool $on): void
    {
        if ((bool) $room->captions_enabled === $on) {
            return;
        }
        $room->forceFill(['captions_enabled' => $on])->save();
        if (! $on) {
            $room->participants()->whereNotNull('captions_consent')->update(['captions_consent' => null, 'captions_consent_at' => null]);
        }
    }

    public function consent(Participant $participant, bool $yes): void
    {
        $participant->forceFill(['captions_consent' => $yes, 'captions_consent_at' => now()])->save();
    }

    /** Peut-on transcrire (et diffuser) la voix de ce participant ? */
    public function accepts(Room $room, Participant $participant): bool
    {
        return (bool) $room->captions_enabled && $participant->captions_consent === true && $participant->status === Participant::ADMITTED;
    }

    /** Ligne finale reçue : gardée pour le compte rendu seulement si la salle est liée à ZUKO. */
    public function keep(Room $room, Participant $participant, string $text): void
    {
        if (! $room->sendsEvents()) {
            return;
        }
        TranscriptLine::query()->create([
            'room_id' => $room->id,
            'participant_id' => $participant->id,
            'speaker' => $participant->name,
            'role' => $participant->role,
            'zuko_user_id' => $participant->zuko_user_id,
            'text' => $text,
            'spoken_at' => now(),
        ]);
    }

    /** Fin de la réunion : compte rendu envoyé à ZUKO, lignes effacées d'ici, sous-titres coupés. */
    public function flushOnEnd(Room $room): ?OutboxEvent
    {
        $lines = TranscriptLine::query()->where('room_id', $room->id)->orderBy('id')->get();
        $event = null;
        if ($lines->isNotEmpty()) {
            $speakers = $room->participants()->where('captions_consent', true)->orderBy('id')->get()
                ->unique(fn (Participant $p) => $p->zuko_user_id !== null ? 'z'.$p->zuko_user_id : $p->role.':'.mb_strtolower($p->name))
                ->map(fn (Participant $p) => ['name' => $p->name, 'role' => $p->role, 'zuko_user_id' => $p->zuko_user_id === null ? null : (int) $p->zuko_user_id])
                ->values()->all();
            $event = $this->events->transcriptSaved($room, 'fr', $lines->map(fn (TranscriptLine $l) => [
                'at' => $l->spoken_at->toIso8601String(),
                'speaker' => $l->speaker,
                'role' => $l->role,
                'zuko_user_id' => $l->zuko_user_id === null ? null : (int) $l->zuko_user_id,
                'text' => $l->text,
            ])->all(), [
                'source' => 'browser',
                'consented' => $speakers,
                'declined' => $room->participants()->where('captions_consent', false)->count(),
            ]);
            TranscriptLine::query()->where('room_id', $room->id)->whereKey($lines->modelKeys())->delete();
        }
        $this->setEnabled($room, false);

        return $event;
    }

    /** Planificateur : rien de plus de 7 jours (lignes jamais envoyées, copies dans la file d'envoi). @return array{lines: int, events: int} */
    public function purgeExpired(): array
    {
        $limit = now()->subDays(self::KEEP_DAYS);
        $lines = TranscriptLine::query()->where('created_at', '<', $limit)->delete();
        $events = 0;
        OutboxEvent::query()->where('event', 'transcript.saved')->where('created_at', '<', $limit)
            ->where('payload', 'like', '%"segments":[{%')->orderBy('id')->get()
            ->each(function (OutboxEvent $row) use (&$events) {
                ZukoEvents::redactTranscript($row);
                $events++;
            });

        return ['lines' => $lines, 'events' => $events];
    }
}
