<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IdentifiesParticipant;
use App\Http\Controllers\Controller;
use App\Models\Room;
use App\Services\Whiteboard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Tableau blanc (GET /api/salle/{code}/tableau) : le dessin actuel, pour qui arrive en cours de réunion.
 * Les traits eux-mêmes passent par les échanges réguliers (message « board », voir App\Services\Whiteboard).
 */
class BoardController extends Controller
{
    use IdentifiesParticipant;

    public function __invoke(Request $request, Room $room, Whiteboard $board): JsonResponse
    {
        $this->admitted($request, $room);

        return response()->json($board->snapshot($room));
    }
}
