<?php

namespace App\Services;

use App\Models\Participant;
use App\Models\Room;
use Illuminate\Support\Carbon;

/**
 * Vie d'une réunion : début (première entrée), arrivées, départs, fin.
 *
 * Fin (« room.ended ») : plus personne depuis 2 minutes, constaté par le planificateur
 * (zukomeet:evenements) ; tout de suite quand le dernier présent part avec « Quitter », ou quand
 * l'organisateur termine la réunion pour tous. Une présence expirée (onglet fermé, réseau coupé)
 * donne « participant.left » au bout de 2 minutes sans nouvelles.
 */
class MeetingLifecycle
{
    public const ABSENCE_SECONDS = 120;

    public function __construct(private readonly ZukoEvents $events) {}

    /** Quelqu'un vient d'entrer dans la réunion (salle sans attente, admis, ou revenu après une absence). */
    public function joined(Participant $participant): void
    {
        $room = $participant->room;
        if ($room->session_started_at === null) {
            $room->forceFill(['session_started_at' => now()])->save();
        }
        $this->events->participantJoined($participant);
    }

    public function waiting(Participant $participant): void
    {
        $this->events->participantWaiting($participant);
    }

    /** Départ (bouton, onglet fermé), refus ou retrait. */
    public function left(Participant $participant): void
    {
        $this->events->participantLeft($participant);
    }

    /** Un participant donné pour parti (présence expirée) revient : nouvelle arrivée. */
    public function cameBack(Participant $participant): void
    {
        $participant->forceFill(['left_event_at' => null, 'admitted_at' => now()])->save();
        $this->joined($participant);
    }

    /** Fin de la réunion : départs pas encore annoncés, puis « room.ended » ; la salle reste réutilisable. */
    public function end(Room $room, ?Carbon $endedAt = null): ?array
    {
        if ($room->session_started_at === null) {
            return null;
        }
        $session = $this->sessionParticipants($room);
        foreach ($session as $participant) {
            if ($participant->admitted_at !== null && $participant->left_event_at === null) {
                $this->events->participantLeft($participant->setRelation('room', $room));
            }
        }

        $summary = $this->summary($room, $endedAt ?? now());
        // Verrou levé : la salle est réutilisable, la prochaine réunion commence ouverte.
        $room->forceFill(['session_started_at' => null, 'locked' => false])->save();
        $this->events->roomEnded($room, $summary);
        app(MeetingNotes::class)->flushOnEnd($room);
        app(MeetingTranscript::class)->flushOnEnd($room);
        // Ce qui ne sert que pendant la réunion : sondages et fichiers partagés.
        $room->polls()->delete();
        app(RoomFiles::class)->purgeRoom($room);
        // Tableau blanc effacé ; un enregistrement encore affiché est remis à zéro.
        app(Whiteboard::class)->clearRoom($room);
        app(MeetingRecording::class)->stop($room);

        return $summary;
    }

    /**
     * Résumé de la réunion en cours (ou qui vient de finir) : durée, personnes, temps passé par chacune.
     * Une personne revenue plusieurs fois (page rechargée) compte une fois, avec son temps total.
     *
     * @return array{started_at: string, ended_at: string, duration_seconds: int, participants: list<array{name: string, role: string, zuko_user_id: ?int, seconds: int}>, guests_joined: int, attendance: list<array{name: string, role: string, joined_at: string, left_at: ?string, seconds: int}>}
     */
    public function summary(Room $room, ?Carbon $endedAt = null): array
    {
        $started = $room->session_started_at ?? now();
        $ended = $endedAt ?? now();
        $people = [];
        $attendance = [];
        foreach ($this->sessionParticipants($room) as $p) {
            if ($p->admitted_at === null) {
                continue;
            }
            // Bilan de présence : une ligne par passage (un navigateur entré dans la salle).
            $attendance[] = [
                'name' => $p->name,
                'role' => $p->role,
                'joined_at' => $p->admitted_at->toIso8601String(),
                'left_at' => ($p->left_at ?? ($p->isPresent() ? null : $p->last_seen_at))?->toIso8601String(),
                'seconds' => $p->secondsInMeeting(),
            ];
            $key = $p->zuko_user_id !== null ? 'zuko:'.$p->zuko_user_id : $p->role.':'.mb_strtolower($p->name);
            $people[$key] ??= ['name' => $p->name, 'role' => $p->role, 'zuko_user_id' => $p->zuko_user_id === null ? null : (int) $p->zuko_user_id, 'seconds' => 0];
            $people[$key]['name'] = $p->name;
            $people[$key]['seconds'] += $p->secondsInMeeting();
        }

        return [
            'started_at' => $started->toIso8601String(),
            'ended_at' => $ended->toIso8601String(),
            'duration_seconds' => max(0, (int) $started->diffInSeconds($ended, true)),
            'participants' => array_values($people),
            'guests_joined' => count(array_filter($people, fn ($p) => $p['role'] === 'guest')),
            // Contrat § 9 : ajouté sans rien retirer.
            'attendance' => $attendance,
        ];
    }

    /** Planificateur : présences expirées puis réunions vides depuis 2 minutes. @return array{left: int, ended: int} */
    public function watch(): array
    {
        $limit = now()->subSeconds(self::ABSENCE_SECONDS);
        $left = 0;
        Participant::query()->with('room')
            ->whereIn('status', [Participant::ADMITTED, Participant::WAITING])
            ->whereNull('left_event_at')
            ->where('last_seen_at', '<', $limit)
            ->orderBy('id')->limit(500)->get()
            ->each(function (Participant $p) use (&$left) {
                $this->events->participantLeft($p);
                $left++;
            });

        $ended = 0;
        foreach (Room::query()->whereNotNull('session_started_at')->get() as $room) {
            $last = $this->lastPresence($room);
            if ($last === null || $last->lt($limit)) {
                $this->end($room, $last);
                $ended++;
            }
        }

        return ['left' => $left, 'ended' => $ended];
    }

    /** Dernier signe de vie dans la réunion : dernière requête ou dernier départ. */
    public function lastPresence(Room $room): ?Carbon
    {
        $last = null;
        foreach ($this->sessionParticipants($room) as $p) {
            foreach ([$p->last_seen_at, $p->left_at] as $at) {
                if ($at !== null && ($last === null || $at->gt($last))) {
                    $last = $at;
                }
            }
        }

        return $last;
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, Participant> */
    private function sessionParticipants(Room $room)
    {
        return $room->participants()
            ->where(fn ($q) => $q->where('admitted_at', '>=', $room->session_started_at)
                ->orWhere(fn ($q) => $q->where('status', Participant::ADMITTED)->whereNull('left_event_at')))
            ->orderBy('id')->get();
    }
}
