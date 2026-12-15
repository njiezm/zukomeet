<?php

namespace App\Http\Controllers;

use App\Models\Participant;
use App\Models\Room;
use App\Services\IceServers;
use App\Services\MeetingLifecycle;
use App\Services\MeetingRecording;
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
        $role = $room->roleFor($user);
        $organizer = $role !== null;

        return view('room', [
            'room' => $room,
            'user' => $user,
            'role' => $role,
            'isHost' => $organizer,
            'actions' => $organizer ? $room->organizerActions() : [],
            // Image du client (salle d'attente, aperçu) ; fiche client pour les organisateurs seulement.
            'branding' => $room->brandingData(),
            'context' => $organizer ? $room->contextData() : null,
            'config' => [
                'code' => $room->code,
                'title' => $room->label(),
                'url' => $room->url(),
                // Message d'invitation : organisateur et heure prévue (si la réunion est programmée).
                'hostName' => $room->host_name,
                'startsAt' => $room->starts_at?->toIso8601String(),
                'isHost' => $organizer,
                'role' => $role ?? 'guest',
                'lobby' => $room->hasLobby(),
                'personal' => $room->isPersonal(),
                'capacity' => $room->capacity(),
                'present' => $room->present()->orderBy('admitted_at')->limit(6)->pluck('name')->all(),
                'iceServers' => app(IceServers::class)->forBrowsers(),
                'files' => ['enabled' => (bool) config('zukomeet.files.enabled'), 'max_mb' => (int) config('zukomeet.files.max_mb')],
                // Compte rendu envoyé à ZUKO (salles liées à ZUKO) ; sinon, sous-titres en direct seulement.
                'transcript' => $room->sendsEvents(),
                // Liens de ZUKO : seulement pour l'organisateur et l'équipe (jamais envoyés aux invités).
                'actions' => $organizer ? $room->organizerActions() : [],
                // Contrat § 9 : fin prévue (minuteur), image du client, suites, langue de l'invitation, verrou.
                'endsAt' => $room->ends_at?->toIso8601String(),
                'branding' => $room->brandingData(),
                'nextBookingUrl' => $room->nextBookingUrl(),
                'feedback' => (bool) $room->feedback,
                'locale' => $room->inviteLocale(),
                'icsUrl' => $room->icsUrl(),
                'locked' => (bool) $room->locked,
                // Fiche client : jamais dans la page d'un invité.
                ...($organizer ? ['context' => $room->contextData()] : []),
                // Enregistrement en cours : annoncé avant même d'entrer (nom de la personne et heure de début).
                'recording' => ($rec = app(MeetingRecording::class)->state($room)) === null ? null : ['by' => $rec['by'], 'since' => $rec['since']],
                'endpoints' => [
                    'join' => route('rooms.join', $room),
                    'sync' => url('/api/salle/'.$room->code.'/sync'),
                    'action' => url('/api/salle/'.$room->code.'/action'),
                    'leave' => url('/api/salle/'.$room->code.'/quitter'),
                    'notes' => url('/api/salle/'.$room->code.'/notes'),
                    'poll' => url('/api/salle/'.$room->code.'/sondage'),
                    'files' => url('/api/salle/'.$room->code.'/fichiers'),
                    'captions' => url('/api/salle/'.$room->code.'/sous-titres'),
                    'feedback' => url('/api/salle/'.$room->code.'/avis'),
                    'board' => url('/api/salle/'.$room->code.'/tableau'),
                    'recording' => url('/api/salle/'.$room->code.'/enregistrement'),
                ],
            ],
        ]);
    }

    /** Salle personnelle : meet.zuko.fr/p/{slug}. */
    public function showPersonal(Request $request, string $slug): View
    {
        return $this->show($request, Room::query()->where('slug', Str::lower($slug))->firstOrFail());
    }

    /** Entrer dans la salle : renvoie l'identifiant et le jeton de ce navigateur pour les échanges. */
    public function join(Request $request, Room $room, MeetingLifecycle $lifecycle): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'audio_only' => ['nullable', 'boolean'],
            'audio' => ['nullable', 'boolean'],
            'video' => ['nullable', 'boolean'],
        ]);
        $user = ZukoUser::get($request);
        $role = $room->roleFor($user);
        $host = $role !== null;
        $name = trim(preg_replace('/\s+/u', ' ', strip_tags($data['name'])));
        if ($name === '') {
            return response()->json(['message' => 'Indiquez votre nom pour que les autres vous reconnaissent.'], 422);
        }

        // Réunion verrouillée par l'organisateur : plus personne de nouveau, sauf l'équipe (organisateurs).
        if ($room->locked && ! $host) {
            return response()->json([
                'message' => 'La réunion est verrouillée : l\'organisateur n\'accepte plus de nouveaux participants pour le moment.',
                'locked' => true,
            ], 423);
        }

        // Salle pleine : seuls ceux qui attendent en salle d'attente peuvent encore arriver (ils entreront à une place libre).
        if ($room->isFull() && ($host || ! $room->hasLobby())) {
            return response()->json([
                'message' => 'La réunion est complète ('.$room->capacity().' personnes au plus). Réessayez quand quelqu\'un sera parti.',
                'full' => true,
            ], 409);
        }

        [$participant, $token] = Participant::enter($room, Str::limit($name, 80, ''), $role, (bool) ($data['audio_only'] ?? false));
        $participant->update(['media' => [
            'audio' => (bool) ($data['audio'] ?? true),
            'video' => ! $participant->audio_only && (bool) ($data['video'] ?? true),
            'screen' => false,
            'hand' => false,
        ], 'zuko_user_id' => $user['uid'] ?? null]);
        $room->forceFill(['last_activity_at' => now()])->save();
        $participant->setRelation('room', $room);
        $participant->status === Participant::WAITING ? $lifecycle->waiting($participant) : $lifecycle->joined($participant);

        return response()->json([
            'id' => $participant->public_id,
            'token' => $token,
            'status' => $participant->status,
            'role' => $participant->role,
            // Les échanges lus commencent ici : rien de ce qui s'est dit avant l'arrivée.
            'after' => (int) $room->signals()->max('id'),
        ], 201);
    }
}
