<?php

namespace Tests\Feature;

use App\Models\Participant;
use App\Models\Signal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SignalingTest extends TestCase
{
    use RefreshDatabase;

    public function test_sync_requires_the_participant_token(): void
    {
        $room = $this->room();
        [$p] = $this->enter($room, 'Paul');

        $this->postJson("/api/salle/{$room->code}/sync")->assertUnauthorized();
        $this->sync($room, ['X-Participant' => $p->public_id, 'X-Participant-Token' => 'faux'])->assertUnauthorized();

        // Le jeton d'une salle ne vaut rien dans une autre.
        $other = $this->room();
        [, $headers] = $this->enter($room, 'Léa');
        $this->sync($other, $headers)->assertUnauthorized();
    }

    public function test_participants_see_each_other_and_exchange_messages(): void
    {
        $room = $this->room();
        [$a, $ha] = $this->enter($room, 'Awa', true);
        [$b, $hb] = $this->enter($room, 'Paul');

        $this->sync($room, $ha, ['media' => ['audio' => false], 'signals' => [
            ['to' => $b->public_id, 'type' => 'description', 'payload' => '{"desc":{"type":"offer"}}'],
            ['to' => $b->public_id, 'type' => 'candidate', 'payload' => '{"cand":{}}'],
        ]])->assertOk()
            ->assertJsonPath('participants.0.name', 'Paul')
            ->assertJsonPath('me.media.audio', false)
            ->assertJsonCount(0, 'signals');

        $response = $this->sync($room, $hb, ['after' => 0])->assertOk()
            ->assertJsonPath('participants.0.name', 'Awa')
            ->assertJsonPath('participants.0.role', 'host')
            ->assertJsonPath('participants.0.media.audio', false)
            ->assertJsonCount(2, 'signals')
            ->assertJsonPath('signals.0.from', $a->public_id)
            ->assertJsonPath('signals.0.type', 'description')
            ->assertJsonPath('signals.1.type', 'candidate');

        // Lecture suivante : seulement ce qui est nouveau.
        $this->sync($room, $hb, ['after' => $response->json('signals.1.id')])->assertJsonCount(0, 'signals');
        // L'auteur ne reçoit pas ses propres messages.
        $this->sync($room, $ha, ['after' => 0])->assertJsonCount(0, 'signals');
    }

    public function test_private_messages_reach_only_their_recipient(): void
    {
        $room = $this->room();
        [, $ha] = $this->enter($room, 'Awa');
        [$b] = $this->enter($room, 'Paul');
        [, $hc] = $this->enter($room, 'Léa');

        $this->sync($room, $ha, ['signals' => [['to' => $b->public_id, 'type' => 'description', 'payload' => '{}']]]);

        $this->sync($room, $hc, ['after' => 0])->assertJsonCount(0, 'signals');
    }

    public function test_chat_goes_to_everyone(): void
    {
        $room = $this->room();
        [, $ha] = $this->enter($room, 'Awa');
        [, $hb] = $this->enter($room, 'Paul');
        [, $hc] = $this->enter($room, 'Léa');

        $this->sync($room, $ha, ['signals' => [['to' => null, 'type' => 'chat', 'payload' => '  Bonjour <script>  ']]]);

        foreach ([$hb, $hc] as $headers) {
            $this->sync($room, $headers, ['after' => 0])
                ->assertJsonPath('signals.0.type', 'chat')
                ->assertJsonPath('signals.0.name', 'Awa')
                ->assertJsonPath('signals.0.payload', 'Bonjour <script>');
        }
    }

    public function test_signals_to_people_outside_the_room_are_dropped(): void
    {
        $room = $this->room();
        [, $ha] = $this->enter($room, 'Awa');
        $other = $this->room();
        [$x] = $this->enter($other, 'Ailleurs');

        $this->sync($room, $ha, ['signals' => [
            ['to' => $x->public_id, 'type' => 'description', 'payload' => '{}'],
            ['to' => null, 'type' => 'description', 'payload' => '{}'],
        ]])->assertOk();

        $this->assertSame(0, Signal::query()->count());
    }

    public function test_only_the_host_can_ask_to_mute(): void
    {
        $room = $this->room();
        [$host, $hh] = $this->enter($room, 'Awa', true);
        [$guest, $hg] = $this->enter($room, 'Paul');

        $this->sync($room, $hg, ['signals' => [['to' => $host->public_id, 'type' => 'mute', 'payload' => '{}']]]);
        $this->assertSame(0, Signal::query()->count());

        $this->withHeaders($hh)->postJson("/api/salle/{$room->code}/action", ['action' => 'mute', 'participant' => $guest->public_id])->assertOk();
        $this->sync($room, $hg, ['after' => 0])->assertJsonPath('signals.0.type', 'mute');

        $this->withHeaders($hg)->postJson("/api/salle/{$room->code}/action", ['action' => 'mute', 'participant' => $host->public_id])->assertForbidden();
    }

    public function test_lobby_admission_by_the_host(): void
    {
        $room = $this->room(['lobby' => true]);
        [, $hh] = $this->enter($room, 'Awa', true);
        [$guest, $hg] = $this->enter($room, 'Paul');
        $this->assertSame(Participant::WAITING, $guest->status);

        // L'invité qui attend ne voit personne et n'envoie rien.
        $this->sync($room, $hg, ['signals' => [['to' => null, 'type' => 'chat', 'payload' => 'Coucou']]])
            ->assertJsonPath('me.status', 'waiting')->assertJsonCount(0, 'participants');
        $this->assertSame(0, Signal::query()->count());

        // L'organisateur le voit en attente, sans le compter parmi les présents.
        $this->sync($room, $hh)->assertJsonCount(0, 'participants')->assertJsonPath('waiting.0.name', 'Paul');

        $this->withHeaders($hh)->postJson("/api/salle/{$room->code}/action", ['action' => 'admit', 'participant' => $guest->public_id])
            ->assertOk()->assertJsonPath('participant.status', 'admitted');
        $this->sync($room, $hg)->assertJsonPath('me.status', 'admitted')->assertJsonPath('participants.0.name', 'Awa');
    }

    public function test_refused_and_removed_participants_are_told(): void
    {
        $room = $this->room(['lobby' => true]);
        [, $hh] = $this->enter($room, 'Awa', true);
        [$waiting, $hw] = $this->enter($room, 'Paul');

        $this->withHeaders($hh)->postJson("/api/salle/{$room->code}/action", ['action' => 'refuse', 'participant' => $waiting->public_id])->assertOk();
        $this->sync($room, $hw)->assertJsonPath('ended', true);

        $room->update(['lobby' => false]);
        [$inside, $hi] = $this->enter($room, 'Léa');
        $this->withHeaders($hh)->postJson("/api/salle/{$room->code}/action", ['action' => 'remove', 'participant' => $inside->public_id])->assertOk();
        $this->sync($room, $hi)->assertJsonPath('ended', true);
    }

    public function test_guests_cannot_use_host_actions(): void
    {
        $room = $this->room(['lobby' => true]);
        [, $hg] = $this->enter($room, 'Paul');
        $room->update(['lobby' => false]);
        [$other] = $this->enter($room, 'Léa');

        $this->withHeaders($hg)->postJson("/api/salle/{$room->code}/action", ['action' => 'remove', 'participant' => $other->public_id])->assertForbidden();
    }

    public function test_host_toggles_the_lobby(): void
    {
        $room = $this->room();
        [, $hh] = $this->enter($room, 'Awa', true);

        $this->withHeaders($hh)->postJson("/api/salle/{$room->code}/action", ['action' => 'lobby', 'value' => true])->assertJsonPath('lobby', true);
        $this->assertTrue($room->fresh()->lobby);
    }

    public function test_admission_is_refused_when_the_room_is_full(): void
    {
        config(['zukomeet.max_participants' => 2]);
        $room = $this->room(['lobby' => true]);
        [, $hh] = $this->enter($room, 'Awa', true);
        [$waiting] = $this->enter($room, 'Paul');
        $room->update(['lobby' => false]);
        $this->enter($room, 'Léa');

        $this->withHeaders($hh)->postJson("/api/salle/{$room->code}/action", ['action' => 'admit', 'participant' => $waiting->public_id])->assertStatus(409);
    }

    public function test_leaving_and_absence_remove_people_from_the_list(): void
    {
        $room = $this->room();
        [, $ha] = $this->enter($room, 'Awa');
        [$b, $hb] = $this->enter($room, 'Paul');
        [$c] = $this->enter($room, 'Léa');

        $this->withHeaders($hb)->postJson("/api/salle/{$room->code}/quitter")->assertNoContent();
        $c->update(['last_seen_at' => now()->subSeconds(20)]);

        $this->sync($room, $ha)->assertJsonCount(0, 'participants');
        $this->assertSame(Participant::LEFT, $b->fresh()->status);
    }

    public function test_payload_size_and_count_are_limited(): void
    {
        $room = $this->room();
        [, $ha] = $this->enter($room, 'Awa');
        [$b] = $this->enter($room, 'Paul');

        $this->sync($room, $ha, ['signals' => [['to' => $b->public_id, 'type' => 'description', 'payload' => str_repeat('x', 70000)]]])->assertStatus(422);
        $this->sync($room, $ha, ['signals' => array_fill(0, 61, ['to' => $b->public_id, 'type' => 'candidate', 'payload' => '{}'])])->assertStatus(422);
        $this->sync($room, $ha, ['signals' => [['to' => $b->public_id, 'type' => 'autre', 'payload' => '{}']]])->assertStatus(422);
    }
}
