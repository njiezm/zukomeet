<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IdentifiesParticipant;
use App\Http\Controllers\Controller;
use App\Models\Participant;
use App\Models\Poll;
use App\Models\PollVote;
use App\Models\Room;
use App\Models\Signal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Sondage rapide (POST /api/salle/{code}/sondage) : l'organisateur ou un co-organisateur pose une question
 * (« create ») et la clôt (« close ») ; chaque participant entré dans la réunion vote une fois (« vote ») ;
 * « show » donne le sondage en cours (arrivée en cours de réunion). Chaque changement est diffusé aux autres
 * par la signalisation (message « poll » avec le décompte), jamais qui a voté quoi.
 */
class PollController extends Controller
{
    use IdentifiesParticipant;

    public function __invoke(Request $request, Room $room): JsonResponse
    {
        $me = $this->admitted($request, $room);
        $action = $request->validate(['action' => ['required', Rule::in(['create', 'vote', 'close', 'show'])]])['action'];

        return match ($action) {
            'create' => $this->create($request, $room, $me),
            'vote' => $this->vote($request, $room, $me),
            'close' => $this->close($request, $room, $me),
            'show' => $this->show($room, $me),
        };
    }

    private function create(Request $request, Room $room, Participant $me): JsonResponse
    {
        abort_unless($me->isOrganizer(), 403, 'Seul l\'organisateur peut lancer un sondage.');
        $data = $request->validate([
            'question' => ['required', 'string', 'max:200'],
            'options' => ['required', 'array', 'min:'.Poll::MIN_OPTIONS, 'max:'.Poll::MAX_OPTIONS],
            'options.*' => ['required', 'string', 'max:80'],
        ], [
            'options.min' => 'Proposez au moins deux réponses.',
            'options.max' => 'Cinq réponses au plus.',
        ]);
        $question = $this->clean($data['question']);
        $options = array_map(fn ($o) => $this->clean($o), $data['options']);
        if ($question === '' || in_array('', $options, true)) {
            throw ValidationException::withMessages(['question' => 'Écrivez la question et chaque réponse.']);
        }
        if (count(array_unique(array_map('mb_strtolower', $options))) !== count($options)) {
            throw ValidationException::withMessages(['options' => 'Deux réponses sont identiques.']);
        }

        // Un seul sondage ouvert à la fois : le précédent est clos.
        $room->polls()->whereNull('closed_at')->update(['closed_at' => now()]);
        $poll = $room->polls()->create(['participant_id' => $me->id, 'author' => $me->name, 'question' => $question, 'options' => $options]);
        $this->broadcast($room, $me, $poll, 'created');

        return response()->json(['poll' => $poll->toPublic() + ['my_vote' => null]], 201);
    }

    private function vote(Request $request, Room $room, Participant $me): JsonResponse
    {
        $data = $request->validate(['poll' => ['required', 'integer'], 'choice' => ['required', 'integer', 'min:0']]);
        $poll = $room->polls()->findOrFail($data['poll']);
        if (! $poll->isOpen()) {
            return response()->json(['message' => 'Ce sondage est clos.', 'poll' => $poll->toPublic() + ['my_vote' => $this->myVote($poll, $me)]], 409);
        }
        if ($data['choice'] >= count((array) $poll->options)) {
            throw ValidationException::withMessages(['choice' => 'Réponse inconnue.']);
        }
        try {
            PollVote::query()->create(['poll_id' => $poll->id, 'participant_id' => $me->id, 'choice' => $data['choice']]);
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => 'Vous avez déjà voté.', 'poll' => $poll->toPublic() + ['my_vote' => $this->myVote($poll, $me)]], 409);
        }
        $this->broadcast($room, $me, $poll, 'voted');

        return response()->json(['poll' => $poll->toPublic() + ['my_vote' => (int) $data['choice']]]);
    }

    private function close(Request $request, Room $room, Participant $me): JsonResponse
    {
        abort_unless($me->isOrganizer(), 403, 'Seul l\'organisateur peut clore le sondage.');
        $poll = $room->polls()->findOrFail($request->validate(['poll' => ['required', 'integer']])['poll']);
        if ($poll->isOpen()) {
            $poll->forceFill(['closed_at' => now()])->save();
            $this->broadcast($room, $me, $poll, 'closed');
        }

        return response()->json(['poll' => $poll->toPublic() + ['my_vote' => $this->myVote($poll, $me)]]);
    }

    private function show(Room $room, Participant $me): JsonResponse
    {
        $poll = $room->polls()->latest('id')->first();

        return response()->json(['poll' => $poll === null ? null : $poll->toPublic() + ['my_vote' => $this->myVote($poll, $me)]]);
    }

    private function myVote(Poll $poll, Participant $me): ?int
    {
        $choice = $poll->votes()->where('participant_id', $me->id)->value('choice');

        return $choice === null ? null : (int) $choice;
    }

    private function broadcast(Room $room, Participant $me, Poll $poll, string $change): void
    {
        Signal::query()->create([
            'room_id' => $room->id,
            'from_participant_id' => $me->id,
            'to_participant_id' => null,
            'type' => 'poll',
            'payload' => json_encode(['change' => $change] + $poll->toPublic(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }

    private function clean(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text));
    }
}
