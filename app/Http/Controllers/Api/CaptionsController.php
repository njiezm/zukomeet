<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IdentifiesParticipant;
use App\Http\Controllers\Controller;
use App\Models\Room;
use App\Services\MeetingTranscript;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Accord (ou refus) d'un participant pour la transcription de sa voix (POST /api/salle/{code}/sous-titres).
 * Sans accord, ses lignes ne sont ni diffusées ni gardées. Il peut changer d'avis à tout moment.
 */
class CaptionsController extends Controller
{
    use IdentifiesParticipant;

    public function __invoke(Request $request, Room $room, MeetingTranscript $transcript): JsonResponse
    {
        $me = $this->admitted($request, $room);
        $consent = (bool) $request->validate(['consent' => ['required', 'boolean']])['consent'];
        if ($consent && ! $room->captions_enabled) {
            return response()->json(['message' => 'Les sous-titres ne sont pas activés dans cette réunion.', 'consent' => $me->captions_consent], 409);
        }
        $transcript->consent($me, $consent);

        return response()->json(['consent' => $consent]);
    }
}
