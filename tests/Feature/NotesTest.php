<?php

namespace Tests\Feature;

use App\Models\Room;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NotesTest extends TestCase
{
    use RefreshDatabase;

    private function notes(Room $room, array $headers, array $body = [])
    {
        return $this->withHeaders($headers)->postJson("/api/salle/{$room->code}/notes", $body);
    }

    private function sentNotes(): array
    {
        return Http::recorded()->map(fn ($pair) => $pair[0]->data())->filter(fn ($d) => $d['event'] === 'notes.saved')->values()->all();
    }

    public function test_only_organizers_see_and_write_notes(): void
    {
        $room = $this->room(['cohost_zuko_user_ids' => [9]]);
        $this->asZuko()->get('/'.$room->code)->assertSee('data-open-panel="notes"', false)->assertSee('data-notes', false);
        $this->flushSession();
        $this->get('/'.$room->code)->assertDontSee('data-open-panel="notes"', false);

        [, $guest] = $this->enter($room, 'Paul');
        [, $cohost] = $this->enter($room, 'Marc', 'cohost');
        $this->notes($room, $guest, ['notes' => 'x'])->assertForbidden();
        $this->notes($room, $cohost, ['notes' => 'Devis à envoyer'])->assertOk()->assertJsonPath('sent', false);

        $this->assertSame('Devis à envoyer', $room->fresh()->notes);
        $this->assertSame('Marc', $room->fresh()->notes_author);
        $this->notes($room, $cohost)->assertJsonPath('notes', 'Devis à envoyer')->assertJsonPath('author', 'Marc');
        $this->notes($room, $cohost, ['notes' => str_repeat('a', 20001)])->assertStatus(422);

        // Dernier enregistrement arrivé juste après « Quitter » : accepté.
        $this->withHeaders($cohost)->postJson("/api/salle/{$room->code}/quitter");
        $this->notes($room, $cohost, ['notes' => 'Devis à envoyer lundi'])->assertOk();
        $this->assertSame('Devis à envoyer lundi', $room->fresh()->notes);
    }

    public function test_autosave_sends_nothing_then_send_and_end_send_only_changes(): void
    {
        Http::fake(['zuko.fr/*' => Http::response(['ok' => true])]);
        $room = $this->room(['external_ref' => 'zuko-rdv-1', 'host_name' => 'Léa Martin']);
        [, $host] = $this->enter($room, 'Léa Martin', true);
        $room->forceFill(['session_started_at' => now()])->save();

        $this->notes($room, $host, ['notes' => 'Premier jet']);
        $this->assertSame([], $this->sentNotes());

        $this->notes($room, $host, ['notes' => "Client OK\r\nDevis lundi", 'send' => true])->assertJsonPath('sent', true);
        $this->notes($room, $host, ['notes' => "Client OK\nDevis lundi", 'send' => true])->assertJsonPath('sent', false);
        $this->assertSame([['notes' => "Client OK\nDevis lundi", 'author' => 'Léa Martin']], array_column($this->sentNotes(), 'data'));

        // Modifiées ensuite sans envoi : envoyées à la fin de la réunion, après « room.ended ».
        $this->notes($room, $host, ['notes' => "Client OK\nDevis lundi\nRelancer mardi"]);
        $this->withHeaders($host)->postJson("/api/salle/{$room->code}/quitter", ['hangup' => true]);

        $events = Http::recorded()->map(fn ($pair) => $pair[0]->data()['event'])->values()->all();
        $this->assertSame(['notes.saved', 'participant.left', 'room.ended', 'notes.saved'], $events);
        $this->assertSame("Client OK\nDevis lundi\nRelancer mardi", $this->sentNotes()[1]['data']['notes']);
    }

    public function test_empty_notes_are_never_sent(): void
    {
        Http::fake(['zuko.fr/*' => Http::response(['ok' => true])]);
        $room = $this->room(['external_ref' => 'zuko-rdv-1']);
        [, $host] = $this->enter($room, 'Léa', true);
        $room->forceFill(['session_started_at' => now()])->save();

        $this->notes($room, $host, ['notes' => '   ', 'send' => true])->assertJsonPath('sent', false);
        $this->withHeaders($host)->postJson("/api/salle/{$room->code}/quitter", ['hangup' => true]);
        $this->assertSame([], $this->sentNotes());
    }
}
