<?php

namespace App\Http\Controllers;

use App\Models\Participant;
use App\Models\Room;
use App\Support\ZukoUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class RoomController extends Controller
{
    /** « Nouvelle réunion » : réservé aux personnes connectées depuis ZUKO. */
    public function store(Request $request): RedirectResponse
    {
        $user = ZukoUser::get($request);
        abort_if($user === null, 403);

        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:160'],
            'lobby' => ['nullable', 'boolean'],
        ]);

        $room = Room::open([
            'title' => filled($data['title'] ?? null) ? trim($data['title']) : null,
            'host_zuko_user_id' => $user['uid'],
            'host_name' => $user['name'],
            'lobby' => (bool) ($data['lobby'] ?? false),
            'created_via' => 'web',
        ]);

        return redirect()->route('rooms.show', $room);
    }

    /** Page de la salle : aperçu caméra et micro, puis la réunion. */
    public function show(Request $request, Room $room): View
    {
        $user = ZukoUser::get($request);

        return view('room', [
            'room' => $room,
            'user' => $user,
            'isHost' => $room->isHostedBy($user),
            'config' => [
                'code' => $room->code,
                'title' => $room->label(),
                'url' => $room->url(),
                'isHost' => $room->isHostedBy($user),
                'lobby' => $room->lobby,
                'capacity' => $room->capacity(),
                'present' => $room->present()->orderBy('admitted_at')->limit(6)->pluck('name')->all(),
                'iceServers' => self::iceServers(),
                'endpoints' => [
                    'join' => route('rooms.join', $room),
                    'sync' => url('/api/salle/'.$room->code.'/sync'),
                    'action' => url('/api/salle/'.$room->code.'/action'),
                    'leave' => url('/api/salle/'.$room->code.'/quitter'),
                ],
            ],
        ]);
    }

    /** Entrer dans la salle : renvoie l'identifiant et le jeton de ce navigateur pour les échanges. */
    public function join(Request $request, Room $room): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'audio_only' => ['nullable', 'boolean'],
            'audio' => ['nullable', 'boolean'],
            'video' => ['nullable', 'boolean'],
        ]);
        $user = ZukoUser::get($request);
        $host = $room->isHostedBy($user);
        $name = trim(preg_replace('/\s+/u', ' ', strip_tags($data['name'])));
        if ($name === '') {
            return response()->json(['message' => 'Indiquez votre nom pour que les autres vous reconnaissent.'], 422);
        }

        // Salle pleine : seuls ceux qui attendent en salle d'attente peuvent encore arriver (ils entreront à une place libre).
        if ($room->isFull() && ($host || ! $room->lobby)) {
            return response()->json([
                'message' => 'La réunion est complète ('.$room->capacity().' personnes au plus). Réessayez quand quelqu\'un sera parti.',
                'full' => true,
            ], 409);
        }

        [$participant, $token] = Participant::enter($room, Str::limit($name, 80, ''), $host, (bool) ($data['audio_only'] ?? false));
        $participant->update(['media' => [
            'audio' => (bool) ($data['audio'] ?? true),
            'video' => ! $participant->audio_only && (bool) ($data['video'] ?? true),
            'screen' => false,
            'hand' => false,
        ]]);
        $room->forceFill(['last_activity_at' => now()])->save();

        return response()->json([
            'id' => $participant->public_id,
            'token' => $token,
            'status' => $participant->status,
            'role' => $participant->role,
            // Les échanges lus commencent ici : rien de ce qui s'est dit avant l'arrivée.
            'after' => (int) $room->signals()->max('id'),
        ], 201);
    }

    /** @return list<array<string, mixed>> */
    public static function iceServers(): array
    {
        $ice = config('zukomeet.ice');
        $servers = [];
        if ($ice['stun'] !== []) {
            $servers[] = ['urls' => $ice['stun']];
        }
        if ($ice['turn'] !== []) {
            $servers[] = ['urls' => $ice['turn'], 'username' => (string) $ice['turn_username'], 'credential' => (string) $ice['turn_credential']];
        }

        return $servers;
    }
}
