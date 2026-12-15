<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IdentifiesParticipant;
use App\Http\Controllers\Controller;
use App\Models\Room;
use App\Models\RoomFeedback;
use App\Services\ZukoEvents;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Note de satisfaction (POST /api/salle/{code}/avis, contrat § 9) : à la fin de la réunion, quand ZUKO l'a
 * demandé (« feedback »), chaque invité entré dans la réunion donne une note de 1 à 5, avec un commentaire
 * facultatif. Une seule note par participant ; ZUKO reçoit « feedback.submitted ».
 */
class FeedbackController extends Controller
{
    use IdentifiesParticipant;

    public const COMMENT_MAX = 500;

    public function __invoke(Request $request, Room $room, ZukoEvents $events): JsonResponse
    {
        // Même jeton que les autres appels ; aussi après le départ (la note se donne sur l'écran de fin).
        $me = $this->participant($request, $room);
        abort_unless($room->feedback, 403, 'Aucune note n\'est demandée pour cette réunion.');
        abort_unless($me->role === 'guest' && $me->admitted_at !== null, 403, 'Réservé aux invités qui ont participé à la réunion.');

        $data = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:'.self::COMMENT_MAX],
        ], [
            'rating.required' => 'Choisissez une note de 1 à 5 étoiles.',
            'rating.between' => 'Choisissez une note de 1 à 5 étoiles.',
            'comment.max' => 'Le commentaire est trop long ('.self::COMMENT_MAX.' caractères au plus).',
        ]);
        $comment = trim(preg_replace('/[^\S\n]+/u', ' ', str_replace("\r", '', strip_tags((string) ($data['comment'] ?? '')))) ?? '');

        if ($room->feedbacks()->where('participant_id', $me->id)->exists()) {
            return $this->already();
        }
        try {
            RoomFeedback::query()->create([
                'room_id' => $room->id,
                'participant_id' => $me->id,
                'rating' => (int) $data['rating'],
                'comment' => $comment === '' ? null : $comment,
            ]);
        } catch (UniqueConstraintViolationException) {
            return $this->already();
        }

        $events->feedbackSubmitted($me->setRelation('room', $room), (int) $data['rating'], $comment === '' ? null : $comment);

        return response()->json(['ok' => true, 'message' => 'Merci pour votre note !'], 201);
    }

    private function already(): JsonResponse
    {
        return response()->json(['message' => 'Vous avez déjà donné votre note. Merci !', 'error' => 'already_rated'], 409);
    }
}
