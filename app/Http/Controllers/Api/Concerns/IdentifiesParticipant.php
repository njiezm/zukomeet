<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\Participant;
use App\Models\Room;
use Illuminate\Http\Request;

/**
 * Navigateur d'une salle : en-têtes X-Participant (identifiant public) et X-Participant-Token (jeton secret,
 * gardé haché). Le jeton d'une salle ne vaut rien dans une autre.
 */
trait IdentifiesParticipant
{
    protected function participant(Request $request, Room $room): Participant
    {
        $id = (string) $request->header('X-Participant');
        $token = (string) $request->header('X-Participant-Token');
        $participant = $id === '' || $token === '' ? null
            : $room->participants()->where('public_id', $id)->first();

        abort_if($participant === null || ! hash_equals($participant->token_hash, hash('sha256', $token)), 401, 'Participant inconnu.');

        return $participant;
    }

    /** Participant entré dans la réunion (pas en salle d'attente, ni parti, ni retiré). */
    protected function admitted(Request $request, Room $room): Participant
    {
        $participant = $this->participant($request, $room);
        abort_unless($participant->status === Participant::ADMITTED, 403, 'Réservé aux participants de la réunion.');

        return $participant;
    }

    protected function organizer(Request $request, Room $room): Participant
    {
        $participant = $this->admitted($request, $room);
        abort_unless($participant->isOrganizer(), 403, 'Réservé à l\'organisateur.');

        return $participant;
    }
}
