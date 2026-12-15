<?php

namespace Tests\Feature;

use App\Models\OutboxEvent;
use App\Models\Participant;
use App\Models\Room;
use App\Services\ZukoEvents;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ZukoEventsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://zuko.fr/api/zukomeet/v1/events';

    private const TOKEN = 'test-api-token-0123456789abcdef0123456789';

    private function zukoRoom(array $attributes = []): Room
    {
        return $this->room($attributes + ['external_ref' => 'zuko-rdv-42']);
    }

    /** Un évènement seul, sans réunion en cours que le planificateur pourrait terminer entre deux essais. */
    private function waitingEvent(): void
    {
        [$p] = $this->enter($this->zukoRoom(['lobby' => true]), 'Paul');
        $p->forceFill(['status' => Participant::REFUSED])->save();
        app(ZukoEvents::class)->participantWaiting($p);
    }

    /** ZUKO répond comme le contrat le prévoit. */
    private function zukoAccepts(): void
    {
        Http::fake(['zuko.fr/*' => Http::response(['ok' => true])]);
    }

    /** @return list<array<string, mixed>> corps des évènements reçus par ZUKO, dans l'ordre */
    private function received(): array
    {
        return Http::recorded()->map(fn ($pair) => $pair[0]->data())->values()->all();
    }

    private function events(): array
    {
        return array_column($this->received(), 'event');
    }

    public function test_arrival_without_lobby_is_sent_with_the_contract_format(): void
    {
        $this->zukoAccepts();
        $room = $this->zukoRoom();

        $this->postJson("/{$room->code}/rejoindre", ['name' => 'Client Visio'])->assertCreated();

        Http::assertSent(function (Request $request) use ($room) {
            $body = $request->data();

            return $request->url() === self::URL
                && $request->method() === 'POST'
                && $request->header('Authorization')[0] === 'Bearer '.self::TOKEN
                && $request->header('Content-Type')[0] === 'application/json'
                && $request->header('X-ZukoMeet-Event-Id')[0] === $body['id']
                && $body['event'] === 'participant.joined'
                && $body['room'] === ['code' => $room->code, 'external_ref' => 'zuko-rdv-42', 'kind' => null, 'host_zuko_user_id' => 7]
                && $body['participant']['name'] === 'Client Visio'
                && $body['participant']['role'] === 'guest'
                && $body['participant']['zuko_user_id'] === null
                && str_contains($request->body(), '"data":{}');
        });
        $this->assertNotNull($room->fresh()->session_started_at);
        $this->assertSame(0, OutboxEvent::query()->pending()->count());
    }

    public function test_lobby_waiting_admission_refusal_and_departure(): void
    {
        $this->zukoAccepts();
        $room = $this->zukoRoom(['lobby' => true]);

        $host = $this->asZuko()->postJson("/{$room->code}/rejoindre", ['name' => 'Awa'])->json();
        $this->flushSession();
        $paul = $this->postJson("/{$room->code}/rejoindre", ['name' => 'Paul'])->json();
        $lea = $this->postJson("/{$room->code}/rejoindre", ['name' => 'Léa'])->json();
        $hostHeaders = ['X-Participant' => $host['id'], 'X-Participant-Token' => $host['token']];

        $this->withHeaders($hostHeaders)->postJson("/api/salle/{$room->code}/action", ['action' => 'admit', 'participant' => $paul['id']])->assertOk();
        $this->withHeaders($hostHeaders)->postJson("/api/salle/{$room->code}/action", ['action' => 'refuse', 'participant' => $lea['id']])->assertOk();
        $this->withHeaders(['X-Participant' => $paul['id'], 'X-Participant-Token' => $paul['token']])
            ->postJson("/api/salle/{$room->code}/quitter")->assertNoContent();

        $this->assertSame(['participant.joined', 'participant.waiting', 'participant.waiting', 'participant.joined', 'participant.left', 'participant.left'], $this->events());
        $received = $this->received();
        $this->assertSame('host', $received[0]['participant']['role']);
        $this->assertSame(7, $received[0]['participant']['zuko_user_id']);
        $this->assertSame(['seconds' => 0], $received[4]['data']);
        $this->assertSame('Paul', $received[5]['participant']['name']);
    }

    public function test_rooms_not_created_by_zuko_send_nothing(): void
    {
        Http::fake();
        foreach ([$this->room(), $this->room(['external_ref' => 'rdv-42'])] as $room) {
            $this->postJson("/{$room->code}/rejoindre", ['name' => 'Paul'])->assertCreated();
        }
        Http::assertNothingSent();
        $this->assertSame(0, OutboxEvent::query()->count());
    }

    public function test_failed_sends_are_queued_and_retried_by_the_scheduler(): void
    {
        Http::fake(['zuko.fr/*' => Http::sequence()
            ->push(['message' => 'Erreur'], 500)
            ->pushFailedConnection()
            ->push(['ok' => false])
            ->push(['ok' => true, 'duplicate' => true])]);
        $this->waitingEvent();

        $event = OutboxEvent::query()->sole();
        $this->assertSame(1, $event->attempts);
        $this->withToken(self::TOKEN)->getJson('/api/v1/health')->assertJsonPath('outbox_pending', 1);

        // Pas encore l'heure du nouvel essai.
        $this->artisan('zukomeet:evenements')->assertSuccessful();
        Http::assertSentCount(1);

        foreach ([2, 5, 10] as $minutes) {
            $this->travel($minutes)->minutes();
            $this->artisan('zukomeet:evenements')->assertSuccessful();
        }
        Http::assertSentCount(4);
        $this->assertNotNull($event->fresh()->sent_at);
        $this->assertSame(4, $event->fresh()->attempts);

        // Même identifiant à chaque essai : ZUKO reconnaît le doublon. « data » reste un objet.
        $ids = Http::recorded()->map(fn ($pair) => $pair[0]->header('X-ZukoMeet-Event-Id')[0])->unique();
        $this->assertCount(1, $ids);
        Http::recorded()->each(fn ($pair) => $this->assertStringContainsString('"data":{}', $pair[0]->body()));
        $this->withToken(self::TOKEN)->getJson('/api/v1/health')->assertJsonPath('outbox_pending', 0);
    }

    public function test_an_event_is_abandoned_after_ten_attempts(): void
    {
        Http::fake(['zuko.fr/*' => Http::response('indisponible', 503)]);
        $this->waitingEvent();

        for ($i = 0; $i < 12; $i++) {
            $this->travel(5)->hours();
            $this->artisan('zukomeet:evenements');
        }

        $event = OutboxEvent::query()->sole();
        $this->assertSame(10, $event->attempts);
        $this->assertNotNull($event->failed_at);
        Http::assertSentCount(10);
    }

    public function test_expired_presence_then_end_of_meeting_detected_by_the_scheduler(): void
    {
        $this->zukoAccepts();
        $room = $this->zukoRoom();
        $awa = $this->asZuko()->postJson("/{$room->code}/rejoindre", ['name' => 'Awa'])->json();
        $this->flushSession();
        $this->postJson("/{$room->code}/rejoindre", ['name' => 'Paul'])->json();

        // Paul ferme son onglet sans prévenir ; Awa reste encore une minute.
        $this->travel(1)->minutes();
        $this->sync($room, ['X-Participant' => $awa['id'], 'X-Participant-Token' => $awa['token']])->assertOk();
        $this->travel(90)->seconds();
        $this->artisan('zukomeet:evenements');
        $this->assertSame(['participant.joined', 'participant.joined', 'participant.left'], $this->events());
        $this->assertSame('Paul', $this->received()[2]['participant']['name']);
        $this->assertSame(['seconds' => 0], $this->received()[2]['data']);

        // Plus personne depuis 2 minutes : départ d'Awa puis fin de la réunion.
        $this->travel(1)->minutes();
        $this->artisan('zukomeet:evenements');
        $this->assertSame(['participant.joined', 'participant.joined', 'participant.left', 'participant.left', 'room.ended'], $this->events());

        $ended = $this->received()[4]['data'];
        $this->assertSame(60, $ended['duration_seconds']);
        $this->assertSame(1, $ended['guests_joined']);
        $this->assertSame([
            ['name' => 'Awa', 'role' => 'host', 'zuko_user_id' => 7, 'seconds' => 60],
            ['name' => 'Paul', 'role' => 'guest', 'zuko_user_id' => null, 'seconds' => 0],
        ], $ended['participants']);
        $this->assertNull($room->fresh()->session_started_at);

        // Rien de plus au passage suivant.
        $this->travel(5)->minutes();
        $this->artisan('zukomeet:evenements');
        Http::assertSentCount(5);
    }

    public function test_coming_back_after_an_absence_is_a_new_arrival(): void
    {
        $this->zukoAccepts();
        $room = $this->zukoRoom();
        [$p, $headers] = $this->enter($room, 'Paul');
        $room->forceFill(['session_started_at' => now()])->save();

        $this->travel(3)->minutes();
        $this->artisan('zukomeet:evenements');
        $this->sync($room, $headers)->assertOk();

        $this->assertSame(['participant.left', 'room.ended', 'participant.joined'], $this->events());
        $this->assertNotNull($room->fresh()->session_started_at);
        $this->assertNull($p->fresh()->left_event_at);
    }

    public function test_hanging_up_last_ends_the_meeting_at_once_and_reloads_count_once(): void
    {
        $this->zukoAccepts();
        $room = $this->zukoRoom();
        $first = $this->postJson("/{$room->code}/rejoindre", ['name' => 'Paul'])->json();
        $this->travel(30)->seconds();
        // Page rechargée : départ sans « Quitter », puis nouvelle arrivée.
        $this->withHeaders(['X-Participant' => $first['id'], 'X-Participant-Token' => $first['token']])->postJson("/api/salle/{$room->code}/quitter");
        $this->assertSame(['participant.joined', 'participant.left'], $this->events());
        $second = $this->postJson("/{$room->code}/rejoindre", ['name' => 'Paul'])->json();
        $this->travel(60)->seconds();
        $this->withHeaders(['X-Participant' => $second['id'], 'X-Participant-Token' => $second['token']])
            ->postJson("/api/salle/{$room->code}/quitter", ['hangup' => true])->assertNoContent();

        $this->assertSame(['participant.joined', 'participant.left', 'participant.joined', 'participant.left', 'room.ended'], $this->events());
        $ended = $this->received()[4]['data'];
        $this->assertSame(90, $ended['duration_seconds']);
        $this->assertSame([['name' => 'Paul', 'role' => 'guest', 'zuko_user_id' => null, 'seconds' => 90]], $ended['participants']);
    }

    public function test_hanging_up_while_others_remain_does_not_end_the_meeting(): void
    {
        $this->zukoAccepts();
        $room = $this->zukoRoom();
        [, $ha] = $this->enter($room, 'Awa', true);
        $this->enter($room, 'Paul');
        $room->forceFill(['session_started_at' => now()])->save();

        $this->withHeaders($ha)->postJson("/api/salle/{$room->code}/quitter", ['hangup' => true]);
        $this->assertSame(['participant.left'], $this->events());
    }

    public function test_transcript_is_ready_to_be_sent(): void
    {
        $this->zukoAccepts();
        $room = $this->zukoRoom();
        app(ZukoEvents::class)->transcriptSaved($room, 'fr', [
            ['at' => now()->toIso8601String(), 'speaker' => 'Awa', 'role' => 'host', 'text' => 'Bonjour à tous.'],
            ['at' => now()->toIso8601String(), 'speaker' => 'Paul', 'role' => 'guest', 'text' => str_repeat('a', 200001)],
        ]);

        $body = $this->received()[0];
        $this->assertSame('transcript.saved', $body['event']);
        $this->assertSame('fr', $body['data']['language']);
        $this->assertCount(1, $body['data']['segments']);
        $this->assertNull($body['participant']);
    }

    public function test_the_scheduler_runs_events_every_minute(): void
    {
        $events = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'zukomeet:evenements'));
        $this->assertSame('* * * * *', $events->expression);
    }
}
