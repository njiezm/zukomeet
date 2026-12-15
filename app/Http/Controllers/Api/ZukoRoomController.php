<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Participant;
use App\Models\Room;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * API interne pour ZUKO (jeton ZUKOMEET_API_TOKEN), contrat § 1 : salle d'un rendez-vous, d'un
 * événement, d'un projet, salle personnelle ou réunion immédiate. Une même référence (external_ref)
 * renvoie toujours la même salle, mise à jour avec les champs envoyés.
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
            'cohost_zuko_user_ids' => ['nullable', 'array', 'max:20'],
            'cohost_zuko_user_ids.*' => ['integer', 'min:1'],
            'slug' => ['nullable', 'string', 'regex:'.Room::SLUG_PATTERN, Rule::notIn(Room::RESERVED_SLUGS)],
            'kind' => ['nullable', Rule::in(['appointment', 'event', 'personal', 'instant'])],
            'actions' => ['nullable', 'array', 'max:6'],
            'actions.*' => ['array'],
            'actions.*.label' => ['required', 'string', 'max:40'],
            'actions.*.url' => ['required', 'string', 'max:500', 'url:https'],
            'actions.*.icon' => ['nullable', 'string', 'max:40', 'regex:/^[a-z0-9-]+$/'],
            'actions.*.push' => ['nullable', 'boolean'],
            'events_url' => ['nullable', 'string', 'max:255', 'url:https'],
        ], [
            'slug.regex' => 'Le slug ne peut contenir que des minuscules, des chiffres et des tirets (3 à 40 caractères).',
            'slug.not_in' => 'Ce slug est réservé.',
        ]);

        $room = filled($data['external_ref'] ?? null)
            ? Room::query()->where('external_ref', $data['external_ref'])->first()
            : null;

        // Slug pris : refusé s'il appartient à un autre organisateur ; sinon il passe à cette salle.
        $slug = $data['slug'] ?? null;
        if ($slug !== null) {
            $owner = Room::query()->where('slug', $slug)->first();
            if ($owner !== null && $owner->id !== $room?->id) {
                if ((int) $owner->host_zuko_user_id !== (int) $data['host_zuko_user_id']) {
                    return response()->json(['message' => 'Cette adresse de salle personnelle est déjà prise.', 'error' => 'slug_taken'], 409);
                }
                if ($room === null && blank($data['external_ref'] ?? null)) {
                    $room = $owner;
                } else {
                    $owner->forceFill(['slug' => null])->save();
                }
            }
        }

        $attributes = [
            'title' => $data['title'] ?? null,
            'host_zuko_user_id' => $data['host_zuko_user_id'],
            'host_name' => $data['host_name'] ?? null,
            'lobby' => (bool) ($data['lobby'] ?? true),
            'starts_at' => $data['starts_at'] ?? null,
        ];
        // Champs v2 : mis à jour seulement s'ils sont envoyés.
        foreach (['slug', 'kind', 'events_url'] as $field) {
            if ($request->exists($field)) {
                $attributes[$field] = $data[$field] ?? null;
            }
        }
        if ($request->exists('cohost_zuko_user_ids')) {
            $attributes['cohost_zuko_user_ids'] = array_values(array_unique(array_map('intval', $data['cohost_zuko_user_ids'] ?? [])));
        }
        if ($request->exists('actions')) {
            $attributes['actions'] = array_map(fn (array $a) => array_filter([
                'label' => trim($a['label']),
                'url' => $a['url'],
                'icon' => $a['icon'] ?? null,
                'push' => (bool) ($a['push'] ?? false),
            ], fn ($v) => $v !== null), $data['actions'] ?? []);
        }

        if ($room !== null) {
            $room->update($attributes);
            $status = 200;
        } else {
            $room = Room::open($attributes + ['external_ref' => $data['external_ref'] ?? null, 'created_via' => 'api']);
            $status = 201;
        }

        // Salle personnelle : salle d'attente toujours active, quoi que dise « lobby ».
        if ($room->isPersonal() && ! $room->lobby) {
            $room->forceFill(['lobby' => true])->save();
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
            'lobby' => $room->hasLobby(),
            'starts_at' => $room->starts_at?->toIso8601String(),
            'external_ref' => $room->external_ref,
            'slug' => $room->slug,
            'kind' => $room->kind,
            'cohost_zuko_user_ids' => array_map('intval', (array) $room->cohost_zuko_user_ids),
            'present' => $room->present()->count(),
            'waiting' => $room->participants()->where('status', Participant::WAITING)
                ->where('last_seen_at', '>=', now()->subSeconds((int) config('zukomeet.presence_seconds')))->count(),
        ];
    }
}
