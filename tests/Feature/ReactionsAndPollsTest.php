<?php

namespace Tests\Feature;

use App\Models\Participant;
use App\Models\Poll;
use App\Models\Signal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReactionsAndPollsTest extends TestCase
{
    use RefreshDatabase;

    private function poll($room, array $headers, array $body)
    {
        return $this->withHeaders($headers)->postJson("/api/salle/{$room->code}/sondage", $body);
    }

    public function test_reactions_reach_everyone_and_only_known_ones_pass(): void
    {
        $room = $this->room();
        [$a, $ha] = $this->enter($room, 'Awa', true);
        [, $hb] = $this->enter($room, 'Paul');

        $this->sync($room, $ha, ['signals' => [
            ['to' => null, 'type' => 'reaction', 'payload' => 'clap'],
            ['to' => null, 'type' => 'reaction', 'payload' => '<img src=x onerror=alert(1)>'],
            ['to' => null, 'type' => 'reaction', 'payload' => 'heart'],
        ]])->assertOk();

        $signals = $this->sync($room, $hb, ['after' => 0])->json('signals');
        $this->assertSame(['clap', 'heart'], array_column($signals, 'payload'));
        $this->assertSame($a->public_id, $signals[0]['from']);

        // Une rafale est limitée à quelques réactions par échange.
        $this->sync($room, $ha, ['signals' => array_fill(0, 10, ['to' => null, 'type' => 'reaction', 'payload' => 'party'])]);
        $this->assertSame(3, Signal::query()->where('payload', 'party')->count());
    }

    public function test_waiting_guests_cannot_react(): void
    {
        $room = $this->room(['lobby' => true]);
        [, $hh] = $this->enter($room, 'Awa', true);
        [, $hg] = $this->enter($room, 'Paul');

        $this->sync($room, $hg, ['signals' => [['to' => null, 'type' => 'reaction', 'payload' => 'clap']]])->assertOk();
        $this->assertSame(0, Signal::query()->count());
        $this->sync($room, $hh, ['after' => 0])->assertJsonCount(0, 'signals');
    }

    public function test_server_only_signals_cannot_be_forged(): void
    {
        $room = $this->room();
        [, $ha] = $this->enter($room, 'Awa');
        [$b] = $this->enter($room, 'Paul');

        $this->sync($room, $ha, ['signals' => [
            ['to' => $b->public_id, 'type' => 'lower', 'payload' => '{}'],
            ['to' => null, 'type' => 'poll', 'payload' => '{"question":"Piège"}'],
        ]])->assertOk();
        $this->assertSame(0, Signal::query()->count());
    }

    public function test_raised_hand_stays_up_until_lowered_by_the_organizer(): void
    {
        $room = $this->room();
        [, $hh] = $this->enter($room, 'Awa', true);
        [$guest, $hg] = $this->enter($room, 'Paul');
        [, $hg2] = $this->enter($room, 'Léa');

        $this->sync($room, $hg, ['media' => ['hand' => true]]);
        $this->sync($room, $hh)->assertJsonPath('participants.0.media.hand', true);

        // Un invité ne peut pas baisser la main d'un autre.
        $this->withHeaders($hg2)->postJson("/api/salle/{$room->code}/action", ['action' => 'lower', 'participant' => $guest->public_id])->assertForbidden();

        $this->withHeaders($hh)->postJson("/api/salle/{$room->code}/action", ['action' => 'lower', 'participant' => $guest->public_id])
            ->assertOk()->assertJsonPath('lowered', 1);
        $this->assertFalse($guest->fresh()->mediaState()['hand']);

        // Le navigateur de l'invité renvoie encore « main levée » avant d'avoir lu la demande : elle reste baissée.
        $response = $this->sync($room, $hg, ['after' => 0, 'media' => ['hand' => true]])->assertJsonPath('me.media.hand', false);
        $this->assertSame('lower', collect($response->json('signals'))->last()['type']);
        $after = collect($response->json('signals'))->max('id');

        // Une fois lue, l'invité peut la relever.
        $this->sync($room, $hg, ['after' => $after, 'media' => ['hand' => true]])->assertJsonPath('me.media.hand', true);

        // « Baisser toutes les mains ».
        $this->sync($room, $hg2, ['media' => ['hand' => true]]);
        $this->withHeaders($hh)->postJson("/api/salle/{$room->code}/action", ['action' => 'lower'])->assertOk()->assertJsonPath('lowered', 2);
    }

    public function test_organizer_runs_a_poll_and_everyone_votes_once(): void
    {
        $room = $this->room(['cohost_zuko_user_ids' => [9]]);
        [, $hh] = $this->enter($room, 'Awa', true);
        [, $hg] = $this->enter($room, 'Paul');
        [, $hg2] = $this->enter($room, 'Léa');

        $this->poll($room, $hg, ['action' => 'create', 'question' => 'On continue ?', 'options' => ['Oui', 'Non']])->assertForbidden();
        $this->poll($room, $hh, ['action' => 'create', 'question' => 'Q', 'options' => ['Seule']])->assertStatus(422);
        $this->poll($room, $hh, ['action' => 'create', 'question' => 'Q', 'options' => ['A', 'B', 'C', 'D', 'E', 'F']])->assertStatus(422);
        $this->poll($room, $hh, ['action' => 'create', 'question' => 'Q', 'options' => ['Oui', ' oui ']])->assertStatus(422);
        $this->poll($room, $hh, ['action' => 'create', 'question' => '   ', 'options' => ['Oui', 'Non']])->assertStatus(422);

        $poll = $this->poll($room, $hh, ['action' => 'create', 'question' => '  Quel  créneau ? ', 'options' => ['Lundi <b>', 'Mardi', 'Jeudi']])
            ->assertCreated()->assertJsonPath('poll.question', 'Quel créneau ?')->assertJsonPath('poll.total', 0)->json('poll');

        // Diffusé aux autres par la signalisation.
        $signal = collect($this->sync($room, $hg, ['after' => 0])->json('signals'))->firstWhere('type', 'poll');
        $this->assertSame('created', json_decode($signal['payload'], true)['change']);
        $this->assertSame('Lundi <b>', json_decode($signal['payload'], true)['options'][0]['label']);

        $this->poll($room, $hg, ['action' => 'vote', 'poll' => $poll['id'], 'choice' => 3])->assertStatus(422);
        $this->poll($room, $hg, ['action' => 'vote', 'poll' => $poll['id'], 'choice' => 1])->assertOk()
            ->assertJsonPath('poll.options.1.votes', 1)->assertJsonPath('poll.my_vote', 1);
        $this->poll($room, $hg, ['action' => 'vote', 'poll' => $poll['id'], 'choice' => 0])->assertStatus(409)->assertJsonPath('poll.my_vote', 1);
        $this->poll($room, $hg2, ['action' => 'vote', 'poll' => $poll['id'], 'choice' => 1])->assertOk()->assertJsonPath('poll.total', 2);

        // L'organisateur voit le décompte en direct, jamais qui a voté quoi.
        $last = collect($this->sync($room, $hh, ['after' => 0])->json('signals'))->where('type', 'poll')->last();
        $payload = json_decode($last['payload'], true);
        $this->assertSame([0, 2, 0], array_column($payload['options'], 'votes'));
        $this->assertStringNotContainsString('Paul', $last['payload']);

        $this->poll($room, $hg, ['action' => 'close', 'poll' => $poll['id']])->assertForbidden();
        $this->poll($room, $hh, ['action' => 'close', 'poll' => $poll['id']])->assertOk()->assertJsonPath('poll.closed', true);
        $this->poll($room, $hg2, ['action' => 'vote', 'poll' => $poll['id'], 'choice' => 0])->assertStatus(409);
        $this->poll($room, $hg, ['action' => 'show'])->assertJsonPath('poll.closed', true)->assertJsonPath('poll.my_vote', 1);
    }

    public function test_cohost_can_run_a_poll_and_a_new_poll_closes_the_previous(): void
    {
        $room = $this->room();
        [$cohost] = Participant::enter($room, 'Marc', 'cohost', false);
        $token = 'x';
        $cohost->forceFill(['token_hash' => hash('sha256', $token)])->save();
        $hc = ['X-Participant' => $cohost->public_id, 'X-Participant-Token' => $token];

        $first = $this->poll($room, $hc, ['action' => 'create', 'question' => 'A ?', 'options' => ['Oui', 'Non']])->assertCreated()->json('poll.id');
        $this->poll($room, $hc, ['action' => 'create', 'question' => 'B ?', 'options' => ['Oui', 'Non']])->assertCreated();
        $this->assertNotNull(Poll::query()->find($first)->closed_at);
    }

    public function test_polls_are_closed_to_the_waiting_room_and_other_rooms(): void
    {
        $room = $this->room(['lobby' => true]);
        [, $hh] = $this->enter($room, 'Awa', true);
        [, $waiting] = $this->enter($room, 'Paul');
        $poll = $this->poll($room, $hh, ['action' => 'create', 'question' => 'Q ?', 'options' => ['Oui', 'Non']])->json('poll');

        $this->poll($room, $waiting, ['action' => 'vote', 'poll' => $poll['id'], 'choice' => 0])->assertForbidden();
        $this->poll($room, $waiting, ['action' => 'show'])->assertForbidden();
        $this->flushHeaders()->postJson("/api/salle/{$room->code}/sondage", ["action" => "show"])->assertUnauthorized();

        $other = $this->room(['lobby' => false]);
        [, $ho] = $this->enter($other, 'Léa');
        $this->poll($other, $ho, ['action' => 'vote', 'poll' => $poll['id'], 'choice' => 0])->assertNotFound();
    }

    public function test_polls_are_deleted_when_the_meeting_ends(): void
    {
        $room = $this->room();
        [, $hh] = $this->enter($room, 'Awa', true);
        $room->forceFill(['session_started_at' => now()])->save();
        $this->poll($room, $hh, ['action' => 'create', 'question' => 'Q ?', 'options' => ['Oui', 'Non']])->assertCreated();

        $this->withHeaders($hh)->postJson("/api/salle/{$room->code}/quitter", ['hangup' => true]);
        $this->assertSame(0, Poll::query()->count());
    }
}
