<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IdentifiesParticipant;
use App\Http\Controllers\Controller;
use App\Models\Participant;
use App\Models\Room;
use App\Models\Signal;
use App\Services\MeetingLifecycle;
use App\Services\MeetingNotes;
use App\Services\MeetingRecording;
use App\Services\MeetingTranscript;
use App\Services\Whiteboard;
use App\Services\ZukoEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Mise en relation des navigateurs d'une salle, par requêtes courtes (sans WebSocket) :
 * chaque navigateur envoie ses messages WebRTC et reçoit ceux qui lui sont destinés,
 * avec la liste des présents. Identification : en-têtes X-Participant et X-Participant-Token.
 */
class RoomSyncController extends Controller
{
    use IdentifiesParticipant;

    private const MAX_SIGNALS_OUT = 200;

    public function __construct(private readonly MeetingLifecycle $lifecycle) {}

    public function sync(Request $request, Room $room): JsonResponse
    {
        $me = $this->participant($request, $room);
        if (in_array($me->status, [Participant::REFUSED, Participant::LEFT, Participant::ENDED], true)) {
            // reason : refused (refusé ou retiré), left (parti), ended (réunion terminée pour tous).
            return response()->json(['me' => $me->toPublic(), 'ended' => true, 'reason' => $me->status]);
        }

        $data = $request->validate([
            'after' => ['nullable', 'integer', 'min:0'],
            'media' => ['nullable', 'array'],
            'media.audio' => ['boolean'],
            'media.video' => ['boolean'],
            'media.screen' => ['boolean'],
            'media.hand' => ['boolean'],
            'signals' => ['nullable', 'array', 'max:60'],
            'signals.*.to' => ['nullable', 'uuid'],
            'signals.*.type' => ['required', Rule::in(Signal::TYPES)],
            'signals.*.payload' => ['required', 'string', 'max:65000'],
        ]);

        $now = now();
        $changes = ['last_seen_at' => $now];
        if (isset($data['media'])) {
            $changes['media'] = array_intersect_key($data['media'], array_flip(['audio', 'video', 'screen', 'hand'])) + $me->mediaState();
            // Main baissée par l'organisateur, pas encore lue par ce navigateur : elle reste baissée.
            if (! empty($changes['media']['hand']) && $room->signals()->where('to_participant_id', $me->id)
                ->where('type', 'lower')->where('id', '>', (int) ($data['after'] ?? 0))->exists()) {
                $changes['media']['hand'] = false;
            }
        }
        $me->forceFill($changes)->save();
        // Donné pour parti (plus de nouvelles depuis 2 minutes) et pourtant de retour : nouvelle arrivée.
        if ($me->left_event_at !== null) {
            $me->setRelation('room', $room);
            if ($me->status === Participant::ADMITTED) {
                $this->lifecycle->cameBack($me);
            } else {
                $me->forceFill(['left_event_at' => null])->save();
                $this->lifecycle->waiting($me);
            }
        }
        if ($room->last_activity_at === null || $room->last_activity_at->lt($now->copy()->subMinute())) {
            $room->forceFill(['last_activity_at' => $now])->save();
        }

        $all = $room->participants()->get(['id', 'public_id', 'name', 'role', 'status', 'audio_only', 'media', 'last_seen_at', 'created_at', 'captions_consent']);
        $byPublic = $all->keyBy('public_id');
        $byId = $all->keyBy('id');

        $board = app(Whiteboard::class);
        if ($me->status === Participant::ADMITTED) {
            $this->store($room, $me, $data['signals'] ?? [], $byPublic, $board);
        }

        // Qui attend en salle d'attente ne voit pas encore qui est dans la réunion.
        $present = $me->status !== Participant::ADMITTED ? collect()
            : $all->filter(fn (Participant $p) => $p->id !== $me->id && $p->isPresent())->values();
        $waiting = $me->isOrganizer()
            ? $all->filter(fn (Participant $p) => $p->status === Participant::WAITING
                && $p->last_seen_at?->gte($now->copy()->subSeconds((int) config('zukomeet.presence_seconds'))))->values()
            : collect();

        $signals = collect();
        if ($me->status === Participant::ADMITTED) {
            $signals = $room->signals()
                ->where('id', '>', (int) ($data['after'] ?? 0))
                ->where(fn ($q) => $q->whereNull('from_participant_id')->orWhere('from_participant_id', '!=', $me->id))
                ->where(fn ($q) => $q->where('to_participant_id', $me->id)->orWhereNull('to_participant_id'))
                ->orderBy('id')->limit(self::MAX_SIGNALS_OUT)
                ->get(['id', 'from_participant_id', 'type', 'payload', 'created_at']);
        }

        $this->prune();

        return response()->json([
            'me' => $me->toPublic(),
            'participants' => $present->map->toPublic()->all(),
            'waiting' => $waiting->map->toPublic()->all(),
            'signals' => $signals->map(fn (Signal $s) => [
                'id' => $s->id,
                'from' => $byId[$s->from_participant_id]->public_id ?? null,
                'name' => $byId[$s->from_participant_id]->name ?? null,
                'type' => $s->type,
                'payload' => $s->payload,
                'at' => $s->created_at?->toIso8601String(),
            ])->all(),
            'capacity' => $room->capacity(),
            'lobby' => $room->hasLobby(),
            'captions' => (bool) $room->captions_enabled,
            'locked' => (bool) $room->locked,
            // Enregistrement en cours ({by, participant, since}) : bandeau chez tous, nouveaux arrivants compris.
            'recording' => $me->status === Participant::ADMITTED ? app(MeetingRecording::class)->state($room, $all) : null,
            // Traits du tableau blanc refusés pendant cet échange (tableau plein, trop rapide…), sinon null.
            'board' => $board->report(),
        ]);
    }

    /** Actions de l'organisateur : faire entrer, refuser, retirer, couper un micro, salle d'attente. */
    public function action(Request $request, Room $room): JsonResponse
    {
        $me = $this->participant($request, $room);
        abort_unless($me->isOrganizer() && $me->status === Participant::ADMITTED, 403);

        $data = $request->validate([
            'action' => ['required', Rule::in(['admit', 'refuse', 'remove', 'mute', 'lower', 'lobby', 'push', 'end', 'captions', 'lock', 'mute_all'])],
            'participant' => ['required_unless:action,lobby,push,end,lower,captions,lock,mute_all', 'nullable', 'uuid'],
            'value' => ['nullable', 'boolean'],
            'index' => ['required_if:action,push', 'nullable', 'integer', 'min:0'],
        ]);

        if ($data['action'] === 'lobby') {
            // Salle personnelle (lien permanent, parfois public) : la salle d'attente ne se désactive pas.
            if ($room->isPersonal()) {
                return response()->json(['message' => 'Dans votre salle personnelle, la salle d\'attente reste toujours active.', 'lobby' => true], 422);
            }
            $room->forceFill(['lobby' => (bool) ($data['value'] ?? false)])->save();

            return response()->json(['lobby' => $room->lobby]);
        }

        if ($data['action'] === 'push') {
            return $this->push($room, $me, (int) $data['index']);
        }

        if ($data['action'] === 'end') {
            return $this->endForAll($room);
        }

        if ($data['action'] === 'lower') {
            return $this->lowerHands($room, $me, $data['participant'] ?? null);
        }

        if ($data['action'] === 'lock') {
            // Verrou : plus personne de nouveau n'entre ; les présents restent (levé à la fin de la réunion).
            $room->forceFill(['locked' => (bool) ($data['value'] ?? false)])->save();

            return response()->json(['locked' => (bool) $room->locked]);
        }

        if ($data['action'] === 'mute_all') {
            return $this->muteAll($room, $me);
        }

        if ($data['action'] === 'captions') {
            app(MeetingTranscript::class)->setEnabled($room, (bool) ($data['value'] ?? false));

            return response()->json(['captions' => (bool) $room->captions_enabled]);
        }

        $target = $room->participants()->where('public_id', $data['participant'])->firstOrFail();
        abort_if($target->id === $me->id, 422);

        switch ($data['action']) {
            case 'admit':
                if ($target->status !== Participant::WAITING) {
                    break;
                }
                if ($room->isFull()) {
                    return response()->json(['message' => 'La réunion est complète : retirez quelqu\'un ou attendez un départ.'], 409);
                }
                $target->forceFill(['status' => Participant::ADMITTED, 'admitted_at' => now()])->save();
                $this->lifecycle->joined($target->setRelation('room', $room));
                break;
            case 'refuse':
                if ($target->status === Participant::WAITING) {
                    $target->forceFill(['status' => Participant::REFUSED, 'left_at' => now()])->save();
                    $this->lifecycle->left($target->setRelation('room', $room));
                }
                break;
            case 'remove':
                $target->forceFill(['status' => Participant::REFUSED, 'left_at' => now()])->save();
                $this->lifecycle->left($target->setRelation('room', $room));
                break;
            case 'mute':
                Signal::query()->create(['room_id' => $room->id, 'from_participant_id' => $me->id, 'to_participant_id' => $target->id, 'type' => 'mute', 'payload' => '{}']);
                break;
        }

        return response()->json(['participant' => $target->fresh()->toPublic()]);
    }

    /** Couper tous les micros (sauf le sien) : chacun reçoit la même demande que pour une coupure individuelle. */
    private function muteAll(Room $room, Participant $me): JsonResponse
    {
        $targets = $room->participants()->where('status', Participant::ADMITTED)->where('id', '!=', $me->id)->get()
            ->filter(fn (Participant $p) => $p->isPresent());
        $now = now();
        if ($targets->isNotEmpty()) {
            Signal::query()->insert($targets->map(fn (Participant $p) => [
                'room_id' => $room->id, 'from_participant_id' => $me->id, 'to_participant_id' => $p->id,
                'type' => 'mute', 'payload' => '{"all":true}', 'created_at' => $now,
            ])->values()->all());
        }

        return response()->json(['muted' => $targets->filter(fn (Participant $p) => $p->mediaState()['audio'])->count(), 'asked' => $targets->count()]);
    }

    /** Baisser la main d'un participant, ou de tous (sans « participant ») : elle reste baissée chez lui. */
    private function lowerHands(Room $room, Participant $me, ?string $publicId): JsonResponse
    {
        if ($publicId !== null) {
            $room->participants()->where('public_id', $publicId)->firstOrFail();
        }
        $targets = $room->participants()->where('status', Participant::ADMITTED)->where('id', '!=', $me->id)
            ->when($publicId !== null, fn ($q) => $q->where('public_id', $publicId))->get()
            ->filter(fn (Participant $p) => $p->mediaState()['hand']);

        foreach ($targets as $target) {
            $target->forceFill(['media' => ['hand' => false] + $target->mediaState()])->save();
            Signal::query()->create(['room_id' => $room->id, 'from_participant_id' => $me->id, 'to_participant_id' => $target->id, 'type' => 'lower', 'payload' => '{}']);
        }

        return response()->json(['lowered' => $targets->count()]);
    }

    /** « Terminer pour tous » : chacun voit « la réunion est terminée », et ZUKO reçoit la fin tout de suite. */
    private function endForAll(Room $room): JsonResponse
    {
        $now = now();
        $room->participants()->whereIn('status', [Participant::ADMITTED, Participant::WAITING])->orderBy('id')->get()
            ->each(function (Participant $p) use ($room, $now) {
                $p->forceFill(['status' => Participant::ENDED, 'left_at' => $now])->save();
                $this->lifecycle->left($p->setRelation('room', $room));
            });
        $summary = $this->lifecycle->end($room);

        return response()->json(['summary' => $summary]);
    }

    /** Afficher en grand chez les invités un lien de la salle prévu pour (« push »), avec un bouton « Ouvrir ». */
    private function push(Room $room, Participant $me, int $index): JsonResponse
    {
        $action = $room->organizerActions()[$index] ?? null;
        if ($action === null || ! $action['push']) {
            return response()->json(['message' => 'Ce lien ne peut pas être montré aux invités.'], 422);
        }
        Signal::query()->create([
            'room_id' => $room->id,
            'from_participant_id' => $me->id,
            'to_participant_id' => null,
            'type' => 'push',
            'payload' => json_encode(['label' => $action['label'], 'url' => $action['url'], 'icon' => $action['icon'], 'by' => $me->name], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        return response()->json(['pushed' => $action['label']]);
    }

    /**
     * Notes de l'organisateur : sans « notes », renvoie les notes actuelles ; avec, les enregistre.
     * « send » : envoyer à ZUKO (panneau fermé, départ) si elles ont changé depuis le dernier envoi.
     */
    public function notes(Request $request, Room $room, MeetingNotes $notes): JsonResponse
    {
        $me = $this->participant($request, $room);
        // Aussi juste après le départ : le dernier enregistrement part en même temps que « Quitter ».
        abort_unless($me->isOrganizer() && $me->status !== Participant::REFUSED && $me->status !== Participant::WAITING, 403);
        $data = $request->validate([
            'notes' => ['nullable', 'string', 'max:'.ZukoEvents::NOTES_MAX],
            'send' => ['nullable', 'boolean'],
        ]);

        $sent = false;
        if ($request->exists('notes')) {
            $sent = $notes->save($room, $me, (string) ($data['notes'] ?? ''), (bool) ($data['send'] ?? false));
        }

        return response()->json([
            'notes' => (string) $room->notes,
            'author' => $room->notes_author,
            'saved_at' => $room->notes_updated_at?->toIso8601String(),
            'sent' => $sent,
        ]);
    }

    /** Départ (bouton « Quitter » ou onglet fermé). */
    public function leave(Request $request, Room $room): Response|JsonResponse
    {
        $me = $this->participant($request, $room);
        if (! in_array($me->status, [Participant::REFUSED, Participant::ENDED], true)) {
            $me->forceFill(['status' => Participant::LEFT, 'left_at' => $me->left_at ?? now()])->save();
        }
        $this->lifecycle->left($me->setRelation('room', $room));
        // Départ (ou onglet fermé) de la personne qui enregistrait : le bandeau disparaît chez tous.
        app(MeetingRecording::class)->stop($room, $me);

        // « Quitter » du dernier présent : la réunion est finie tout de suite (sinon, le planificateur
        // la termine après 2 minutes sans personne, ce qui laisse le temps de recharger la page).
        $summary = null;
        if ($request->boolean('hangup') && $room->session_started_at !== null && ! $room->present()->exists()) {
            $summary = $this->lifecycle->end($room);
        }

        // Organisateur : de quoi afficher l'écran de fin (durée, participants ; les liens sont déjà dans la page).
        if (! $me->isOrganizer()) {
            return response()->noContent();
        }

        return response()->json(['summary' => $summary ?? ($room->session_started_at !== null ? $this->lifecycle->summary($room) : null)]);
    }

    /** @param  \Illuminate\Support\Collection<string, Participant>  $byPublic */
    private function store(Room $room, Participant $me, array $signals, $byPublic, Whiteboard $board): void
    {
        $rows = [];
        $now = now();
        $reactions = 0;
        $transcript = app(MeetingTranscript::class);
        foreach ($signals as $signal) {
            $type = $signal['type'];
            $to = isset($signal['to']) ? $byPublic->get($signal['to']) : null;

            // Liens montrés aux invités, mains baissées, sondages : créés par le serveur seulement.
            if (in_array($type, Signal::SERVER_ONLY, true)) {
                continue;
            }
            // Sous-titres : seulement d'un participant qui a accepté, quand l'organisateur les a activés.
            if ($type === 'caption') {
                $text = trim(preg_replace('/\s+/u', ' ', mb_substr((string) $signal['payload'], 0, MeetingTranscript::LINE_MAX)) ?? '');
                if ($text !== '' && $transcript->accepts($room, $me)) {
                    $rows[] = ['room_id' => $room->id, 'from_participant_id' => $me->id, 'to_participant_id' => null, 'type' => 'caption', 'payload' => $text, 'created_at' => $now];
                    $transcript->keep($room, $me, $text);
                }

                continue;
            }
            // Réaction rapide : à tous, seulement une des réactions prévues, quelques-unes par échange.
            if ($type === 'reaction') {
                if (in_array($signal['payload'], Signal::REACTIONS, true) && ++$reactions <= Signal::MAX_REACTIONS_PER_SYNC) {
                    $rows[] = ['room_id' => $room->id, 'from_participant_id' => $me->id, 'to_participant_id' => null, 'type' => 'reaction', 'payload' => $signal['payload'], 'created_at' => $now];
                }

                continue;
            }
            // Tableau blanc : vérifié, gardé pour les nouveaux arrivants, rediffusé sous la forme refaite par le serveur.
            if ($type === 'board') {
                $payload = $board->accept($room, $me, (string) $signal['payload']);
                if ($payload !== null) {
                    $rows[] = ['room_id' => $room->id, 'from_participant_id' => $me->id, 'to_participant_id' => null, 'type' => 'board', 'payload' => $payload, 'created_at' => $now];
                }

                continue;
            }
            if ($type === 'chat') {
                $text = trim(mb_substr((string) $signal['payload'], 0, 2000));
                if ($text === '') {
                    continue;
                }
                $rows[] = ['room_id' => $room->id, 'from_participant_id' => $me->id, 'to_participant_id' => null, 'type' => 'chat', 'payload' => $text, 'created_at' => $now];

                continue;
            }
            // Messages WebRTC et demandes de l'organisateur : toujours à une personne entrée dans la salle.
            if ($to === null || $to->id === $me->id || $to->status !== Participant::ADMITTED || ($type === 'mute' && ! $me->isOrganizer())) {
                continue;
            }
            $rows[] = ['room_id' => $room->id, 'from_participant_id' => $me->id, 'to_participant_id' => $to->id, 'type' => $type, 'payload' => $signal['payload'], 'created_at' => $now];
        }

        if ($rows !== []) {
            Signal::query()->insert($rows);
        }
    }

    /** Messages de mise en relation trop anciens : effacés de temps en temps, sans tâche planifiée. */
    private function prune(): void
    {
        if (random_int(1, 50) === 1) {
            DB::table('signals')->where('created_at', '<', now()->subSeconds((int) config('zukomeet.signal_ttl_seconds')))->delete();
        }
    }
}
