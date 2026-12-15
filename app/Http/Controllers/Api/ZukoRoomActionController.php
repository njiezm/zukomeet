<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Participant;
use App\Models\Room;
use App\Models\Signal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ZUKO propose un lien pendant la réunion (contrat § 8) : « Signer le devis »… Le lien rejoint ceux de
 * l'organisateur ; avec « push » (par défaut), il s'affiche en grand chez les invités présents, au prochain
 * échange de leur navigateur (quelques secondes) ; 409 si aucun invité n'est là. Seulement en https, sur le
 * domaine de ZUKO (ZUKO_URL).
 */
class ZukoRoomActionController extends Controller
{
    public const MAX_ACTIONS = 6;

    public function __invoke(Request $request, string $ref): JsonResponse
    {
        $room = Room::query()->where('external_ref', $ref)->first();
        if ($room === null) {
            return response()->json(['message' => 'Aucune salle pour cette référence.', 'error' => 'room_not_found'], 404);
        }

        $data = $request->validate([
            'label' => ['required', 'string', 'max:40'],
            'url' => ['bail', 'required', 'string', 'max:500', 'url:https', function (string $attribute, mixed $value, \Closure $fail) {
                if (! self::onZuko((string) $value)) {
                    $fail('Le lien doit être une adresse https de ZUKO.');
                }
            }],
            'icon' => ['nullable', 'string', 'max:40', 'regex:/^[a-z0-9-]+$/'],
            'push' => ['nullable', 'boolean'],
        ], [
            'url.url' => 'Le lien doit être une adresse https de ZUKO.',
            'label.max' => 'Le libellé fait 40 caractères au plus.',
        ]);
        $label = trim(preg_replace('/\s+/u', ' ', $data['label']));
        if ($label === '') {
            return response()->json(['message' => 'Le libellé est vide.', 'errors' => ['label' => ['Le libellé est vide.']]], 422);
        }
        $action = array_filter([
            'label' => $label,
            'url' => $data['url'],
            'icon' => $data['icon'] ?? null,
            'push' => (bool) ($data['push'] ?? true),
        ], fn ($v) => $v !== null);

        $present = $room->present()->get(['id', 'role']);
        $guests = $present->reject(fn (Participant $p) => $p->isOrganizer());
        // À montrer aux invités, mais aucun invité dans la réunion : rien n'est changé, ZUKO peut réessayer.
        if ($action['push'] && $guests->isEmpty()) {
            return response()->json([
                'message' => $present->isEmpty() ? 'Personne dans la réunion pour le moment.' : 'Aucun invité dans la réunion pour le moment.',
                'error' => 'no_guest',
                'present' => $present->count(),
                'guests' => 0,
            ], 409);
        }

        // Même adresse : le lien est remplacé ; sinon ajouté à la fin (les plus anciens partent au-delà de 6).
        $actions = array_values(array_filter((array) $room->actions, fn ($a) => is_array($a) && ($a['url'] ?? null) !== $action['url']));
        $actions[] = $action;
        $room->forceFill(['actions' => array_slice($actions, -self::MAX_ACTIONS)])->save();
        $clean = $room->organizerActions();
        $shown = end($clean);
        $pushed = $shown['push'];
        $now = now();
        $rows = [];
        if ($pushed) {
            $payload = json_encode(['label' => $shown['label'], 'url' => $shown['url'], 'icon' => $shown['icon'], 'by' => null], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            foreach ($guests as $guest) {
                $rows[] = ['room_id' => $room->id, 'from_participant_id' => null, 'to_participant_id' => $guest->id, 'type' => 'push', 'payload' => $payload, 'created_at' => $now];
            }
        }
        // Organisateurs présents : la liste des liens à jour, et si le lien a été montré aux invités.
        $notice = json_encode(['actions' => $clean, 'added' => $shown, 'shown' => $pushed, 'guests' => $guests->count()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach ($present->filter(fn (Participant $p) => $p->isOrganizer()) as $organizer) {
            $rows[] = ['room_id' => $room->id, 'from_participant_id' => null, 'to_participant_id' => $organizer->id, 'type' => 'action', 'payload' => $notice, 'created_at' => $now];
        }
        if ($rows !== []) {
            Signal::query()->insert($rows);
        }

        return response()->json([
            'ok' => true,
            'action' => $shown,
            'pushed' => $pushed,
            'present' => $present->count(),
            'guests' => $guests->count(),
        ]);
    }

    /** https, sur l'hôte exact de ZUKO_URL (même port), sans identifiants dans l'adresse. */
    public static function onZuko(string $url): bool
    {
        $parts = parse_url($url);
        $zuko = parse_url((string) config('zukomeet.zuko.url'));
        if (! is_array($parts) || ! is_array($zuko) || empty($zuko['host'])) {
            return false;
        }

        return strtolower($parts['scheme'] ?? '') === 'https'
            && ! isset($parts['user']) && ! isset($parts['pass'])
            && strtolower($parts['host'] ?? '') === strtolower($zuko['host'])
            && ($parts['port'] ?? 443) === ($zuko['port'] ?? 443);
    }
}
