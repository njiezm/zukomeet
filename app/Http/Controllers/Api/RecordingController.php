<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IdentifiesParticipant;
use App\Http\Controllers\Controller;
use App\Models\Room;
use App\Services\MeetingRecording;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Enregistrement (POST /api/salle/{code}/enregistrement, action « start » ou « stop ») : seulement l'état
 * (qui enregistre, depuis quand), montré à tous. Le fichier reste sur l'ordinateur de l'organisateur.
 */
class RecordingController extends Controller
{
    use IdentifiesParticipant;

    public function __invoke(Request $request, Room $room, MeetingRecording $recording): JsonResponse
    {
        $action = $request->validate(['action' => ['required', Rule::in(['start', 'stop'])]])['action'];

        if ($action === 'stop') {
            $me = $this->participant($request, $room);
            $recording->stop($room, $me);

            return response()->json(['recording' => $recording->state($room)]);
        }

        $me = $this->organizer($request, $room);
        $state = $recording->start($room, $me);
        if ($state === null) {
            $current = $recording->state($room);

            return response()->json(['message' => ($current['by'] ?? 'Quelqu\'un').' enregistre déjà la réunion.', 'recording' => $current], 409);
        }

        return response()->json(['recording' => $state]);
    }
}
