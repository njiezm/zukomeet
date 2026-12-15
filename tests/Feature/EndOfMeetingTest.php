<?php

namespace Tests\Feature;

use App\Models\Participant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EndOfMeetingTest extends TestCase
{
    use RefreshDatabase;

    public function test_organizer_gets_a_summary_when_leaving_guests_do_not(): void
    {
        $room = $this->room();
        [, $host] = $this->enter($room, 'Awa', true);
        [, $guest] = $this->enter($room, 'Paul');
        $room->forceFill(['session_started_at' => now()])->save();
        $this->travel(10)->minutes();
        $this->sync($room, $guest);
        $this->sync($room, $host);

        $this->withHeaders($guest)->postJson("/api/salle/{$room->code}/quitter", ['hangup' => true])->assertNoContent();
        $this->withHeaders($host)->postJson("/api/salle/{$room->code}/quitter", ['hangup' => true])->assertOk()
            ->assertJsonPath('summary.duration_seconds', 600)
            ->assertJsonPath('summary.guests_joined', 1)
            ->assertJsonPath('summary.participants.0.name', 'Awa')
            ->assertJsonPath('summary.participants.0.role', 'host')
            ->assertJsonPath('summary.participants.1.name', 'Paul')
            ->assertJsonPath('summary.participants.1.seconds', 600);
        $this->assertNull($room->fresh()->session_started_at);
    }

    public function test_end_screen_shows_actions_to_the_organizer_and_thanks_to_guests(): void
    {
        $room = $this->room(['actions' => [['label' => 'Facturer', 'url' => 'https://zuko.fr/factures/nouvelle', 'icon' => 'file-invoice-dollar']]]);

        $this->asZuko()->get('/'.$room->code)->assertSee('Et maintenant ?')->assertSee('Facturer')
            ->assertSee('data-summary', false)->assertSee('Terminer pour tous');
        $this->flushSession();
        $this->get('/'.$room->code)->assertDontSee('Et maintenant ?')->assertDontSee('Facturer')
            ->assertDontSee('data-summary', false)->assertDontSee('Terminer pour tous');
    }

    public function test_organizer_ends_the_meeting_for_everyone(): void
    {
        // Heure figée : sinon, au passage d'une seconde, l'entrée de Paul précède le début de la réunion.
        $this->freezeSecond();
        Http::fake(['zuko.fr/*' => Http::response(['ok' => true])]);
        $room = $this->room(['external_ref' => 'zuko-rdv-8', 'lobby' => true]);
        [, $host] = $this->enter($room, 'Awa', true);
        [$paul, $guest] = $this->enter($room, 'Paul');
        [$lea, $waiting] = $this->enter($room, 'Léa');
        $paul->forceFill(['status' => Participant::ADMITTED, 'admitted_at' => now()])->save();
        $room->forceFill(['session_started_at' => now()])->save();

        $this->withHeaders($guest)->postJson("/api/salle/{$room->code}/action", ['action' => 'end'])->assertForbidden();
        $this->withHeaders($host)->postJson("/api/salle/{$room->code}/action", ['action' => 'end'])->assertOk()
            ->assertJsonPath('summary.participants.1.name', 'Paul');

        $this->sync($room, $guest)->assertJsonPath('ended', true)->assertJsonPath('reason', 'ended');
        $this->sync($room, $waiting)->assertJsonPath('ended', true)->assertJsonPath('reason', 'ended');
        $this->sync($room, $host)->assertJsonPath('reason', 'ended');

        $events = Http::recorded()->map(fn ($pair) => $pair[0]->data()['event'])->values()->all();
        $this->assertSame(['participant.left', 'participant.left', 'participant.left', 'room.ended'], $events);
        $this->assertNull($room->fresh()->session_started_at);

        // La salle reste utilisable : une nouvelle réunion commence à la prochaine arrivée.
        $this->asZuko()->postJson("/{$room->code}/rejoindre", ['name' => 'Awa'])->assertJsonPath('status', 'admitted');
        $this->assertNotNull($room->fresh()->session_started_at);
        $this->assertSame(Participant::ENDED, $lea->fresh()->status);
    }
}
