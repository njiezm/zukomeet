<?php

namespace App\Services;

use App\Models\Participant;
use App\Models\Room;
use Illuminate\Support\Collection;

/**
 * Enregistrement de la réunion : fait entièrement dans le navigateur de l'organisateur (rien n'arrive au
 * serveur). Le serveur garde seulement qui enregistre et depuis quand, rendu à chaque échange (« recording »)
 * pour que chacun, nouveaux arrivants compris, voie le bandeau « Enregistrement en cours ».
 *
 * L'état est remis à zéro quand l'organisateur arrête, quitte, ferme l'onglet (départ ou plus de nouvelles
 * depuis GRACE_SECONDS), est retiré, ou à la fin de la réunion ; et au-delà de MAX_HOURS de toute façon.
 */
class MeetingRecording
{
    /** Le navigateur arrête l'enregistrement au bout de 3 heures ; l'état ne peut pas durer plus. */
    public const MAX_HOURS = 3;

    /** Organisateur sans nouvelles depuis ce délai : l'enregistrement est considéré comme arrêté. */
    public const GRACE_SECONDS = 30;

    /** Démarre (ou confirme) l'enregistrement de $me. Null : quelqu'un d'autre enregistre déjà. */
    public function start(Room $room, Participant $me): ?array
    {
        $state = $this->state($room);
        if ($state !== null && (int) $room->recording_participant_id !== $me->id) {
            return null;
        }
        if ($state === null) {
            $room->forceFill([
                'recording_participant_id' => $me->id,
                'recording_by' => mb_substr($me->name, 0, 80),
                'recording_started_at' => now(),
            ])->save();
        }

        return $this->publicState($room, $me->public_id);
    }

    /** Arrêt : seulement par la personne qui enregistre (ou sans $by : remise à zéro). */
    public function stop(Room $room, ?Participant $by = null): bool
    {
        if ($room->recording_participant_id === null || ($by !== null && (int) $room->recording_participant_id !== $by->id)) {
            return false;
        }
        $room->forceFill(['recording_participant_id' => null, 'recording_by' => null, 'recording_started_at' => null])->save();

        return true;
    }

    /**
     * État montré à tous : {by, participant, since} ou null. Remis à zéro si la personne qui enregistre
     * n'est plus là. $all : participants de la salle déjà lus (échange régulier), pour éviter une requête.
     *
     * @param  Collection<int, Participant>|null  $all
     */
    public function state(Room $room, ?Collection $all = null): ?array
    {
        if ($room->recording_participant_id === null) {
            return null;
        }
        $id = (int) $room->recording_participant_id;
        $recorder = $all?->firstWhere('id', $id) ?? Participant::query()->find($id);
        $grace = max(self::GRACE_SECONDS, (int) config('zukomeet.presence_seconds'));
        $gone = $recorder === null || $recorder->status !== Participant::ADMITTED || $recorder->room_id !== null && (int) $recorder->room_id !== $room->id
            || $recorder->last_seen_at === null || $recorder->last_seen_at->lt(now()->subSeconds($grace))
            || $room->recording_started_at === null || $room->recording_started_at->lt(now()->subHours(self::MAX_HOURS)->subMinutes(5));
        if ($gone) {
            $this->stop($room);

            return null;
        }

        return $this->publicState($room, $recorder->public_id);
    }

    /** Planificateur : enregistrements dont l'organisateur n'est plus là (onglet fermé sans prévenir). */
    public function resetStale(): int
    {
        $n = 0;
        foreach (Room::query()->whereNotNull('recording_participant_id')->get() as $room) {
            if ($this->state($room) === null) {
                $n++;
            }
        }

        return $n;
    }

    private function publicState(Room $room, string $publicId): array
    {
        return [
            'by' => (string) $room->recording_by,
            'participant' => $publicId,
            'since' => $room->recording_started_at?->toIso8601String(),
        ];
    }
}
