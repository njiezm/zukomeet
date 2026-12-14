<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Participant;
use App\Models\Room;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * API interne pour ZUKO (jeton ZUKOMEET_API_TOKEN) : salle d'un rendez-vous « Visio ».
 * Une même référence (external_ref) renvoie toujours la même salle.
 */
class ZukoRoomController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:160'],
            'host_zuko_user_id' => ['required', 'integer', 'min:1'],
            'host_name' => ['nullable', 'string', 'max:120'],
            'lobby' => ['nullable', 'boolean'],
            'starts_at' => ['nullable', 'date'],
            'external_ref' => ['nullable', 'string', 'max:64'],
        ]);

        $room = filled($data['external_ref'] ?? null)
            ? Room::query()->where('external_ref', $data['external_ref'])->first()
            : null;

        $attributes = [
            'title' => $data['title'] ?? null,
            'host_zuko_user_id' => $data['host_zuko_user_id'],
            'host_name' => $data['host_name'] ?? null,
            'lobby' => (bool) ($data['lobby'] ?? true),
            'starts_at' => $data['starts_at'] ?? null,
        ];

        if ($room !== null) {
            $room->update($attributes);
            $status = 200;
        } else {
            $room = Room::open($attributes + ['external_ref' => $data['external_ref'] ?? null, 'created_via' => 'api']);
            $status = 201;
        }

        return response()->json($this->present($room), $status);
    }

    public function show(Room $room): JsonResponse
    {
        return response()->json($this->present($room));
    }

    private function present(Room $room): array
    {
        return [
            'code' => $room->code,
            'url' => $room->url(),
            'title' => $room->title,
            'lobby' => $room->lobby,
            'starts_at' => $room->starts_at?->toIso8601String(),
            'external_ref' => $room->external_ref,
            'present' => $room->present()->count(),
            'waiting' => $room->participants()->where('status', Participant::WAITING)
                ->where('last_seen_at', '>=', now()->subSeconds((int) config('zukomeet.presence_seconds')))->count(),
        ];
    }
}
