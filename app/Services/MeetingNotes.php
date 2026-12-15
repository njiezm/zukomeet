<?php

namespace App\Services;

use App\Models\Participant;
use App\Models\Room;

/**
 * Notes de l'organisateur (et des co-organisateurs) : enregistrées à chaque frappe (quelques secondes
 * après), envoyées à ZUKO (« notes.saved ») quand l'organisateur ferme le panneau ou quitte la réunion,
 * et à la fin de la réunion si elles ont changé depuis le dernier envoi.
 */
class MeetingNotes
{
    public function __construct(private readonly ZukoEvents $events) {}

    public function save(Room $room, Participant $author, string $notes, bool $send): bool
    {
        $notes = mb_substr(str_replace("\r\n", "\n", $notes), 0, ZukoEvents::NOTES_MAX);
        if ($notes !== (string) $room->notes) {
            $room->forceFill(['notes' => $notes, 'notes_author' => $author->name, 'notes_updated_at' => now()])->save();
        }

        return $send && $this->send($room);
    }

    /** Fin de réunion : envoie les notes si elles ont changé depuis le dernier envoi. */
    public function flushOnEnd(Room $room): bool
    {
        return $this->send($room);
    }

    private function send(Room $room): bool
    {
        $notes = (string) $room->notes;
        $hash = hash('sha256', $notes);
        if ($room->notes_sent_hash === $hash || ($room->notes_sent_hash === null && trim($notes) === '')) {
            return false;
        }
        $room->forceFill(['notes_sent_hash' => $hash])->save();
        $this->events->notesSaved($room, $notes, (string) ($room->notes_author ?: $room->host_name ?: 'Organisateur'));

        return $room->sendsEvents();
    }
}
