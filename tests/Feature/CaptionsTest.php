<?php

namespace Tests\Feature;

use App\Models\OutboxEvent;
use App\Models\Participant;
use App\Models\Signal;
use App\Models\TranscriptLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CaptionsTest extends TestCase
{
    use RefreshDatabase;

    private function action($room, array $headers, array $body)
    {
        return $this->withHeaders($headers)->postJson("/api/salle/{$room->code}/action", $body);
    }

    private function consent($room, array $headers, bool $yes)
    {
        return $this->withHeaders($headers)->postJson("/api/salle/{$room->code}/sous-titres", ['consent' => $yes]);
    }

    private function say($room, array $headers, string $text)
    {
        return $this->sync($room, $headers, ['signals' => [['to' => null, 'type' => 'caption', 'payload' => $text]]]);
    }

    private function transcripts(): array
    {
        return Http::recorded()->map(fn ($pair) => $pair[0]->data())->filter(fn ($d) => $d['event'] === 'transcript.saved')->values()->all();
    }

    public function test_captions_are_off_by_default_and_only_organizers_turn_them_on(): void
    {
        $room = $this->room();
        [, $hh] = $this->enter($room, 'Awa', true);
        [, $hg] = $this->enter($room, 'Paul');

        $this->sync($room, $hg)->assertJsonPath('captions', false)->assertJsonPath('me.captions', null);
        $this->consent($room, $hg, true)->assertStatus(409);
        $this->say($room, $hg, 'Bonjour');
        $this->assertSame(0, Signal::query()->where('type', 'caption')->count());

        $this->action($room, $hg, ['action' => 'captions', 'value' => true])->assertForbidden();
        $this->action($room, $hh, ['action' => 'captions', 'value' => true])->assertOk()->assertJsonPath('captions', true);
        $this->sync($room, $hg)->assertJsonPath('captions', true);
    }

    public function test_only_voices_of_people_who_accepted_are_shared_and_kept(): void
    {
        $room = $this->room(['external_ref' => 'zuko-rdv-5']);
        Http::fake(['zuko.fr/*' => Http::response(['ok' => true])]);
        [$host, $hh] = $this->enter($room, 'Léa Martin', true);
        [, $hg] = $this->enter($room, 'Paul');
        [, $hr] = $this->enter($room, 'Marc');
        $host->forceFill(['zuko_user_id' => 7])->save();
        $this->action($room, $hh, ['action' => 'captions', 'value' => true]);

        // Pas encore répondu, puis refus : rien n'est diffusé ni gardé.
        $this->say($room, $hr, 'Je ne veux pas être transcrit');
        $this->consent($room, $hr, false)->assertOk()->assertJsonPath('consent', false);
        $this->say($room, $hr, 'Toujours pas');

        $this->consent($room, $hh, true)->assertOk();
        $this->consent($room, $hg, true)->assertOk();
        $this->say($room, $hh, '  Bonjour   à tous ');
        $this->say($room, $hg, '<b>Bonjour</b> '.str_repeat('a', 600));

        $this->assertSame(2, Signal::query()->where('type', 'caption')->count());
        $this->assertSame(['Léa Martin', 'Paul'], TranscriptLine::query()->orderBy('id')->pluck('speaker')->all());
        $this->assertSame(500, mb_strlen(TranscriptLine::query()->orderByDesc('id')->value('text')));

        // Les autres reçoivent la ligne (texte brut, affiché sans interprétation), Marc voit qui est transcrit.
        $signals = collect($this->sync($room, $hr, ['after' => 0])->json('signals'))->where('type', 'caption')->values();
        $this->assertSame('Bonjour à tous', $signals[0]['payload']);
        $this->assertSame('Léa Martin', $signals[0]['name']);
        $this->assertStringStartsWith('<b>Bonjour</b>', $signals[1]['payload']);
        $people = collect($this->sync($room, $hr)->json('participants'))->keyBy('name');
        $this->assertTrue($people['Paul']['captions']);

        // Fin de la réunion : compte rendu envoyé à ZUKO, puis plus rien dans ZUKO Meet.
        $room->forceFill(['session_started_at' => now()])->save();
        $this->action($room, $hh, ['action' => 'end'])->assertOk();

        $sent = $this->transcripts();
        $this->assertCount(1, $sent);
        $data = $sent[0]['data'];
        $this->assertSame('fr', $data['language']);
        $this->assertSame(['Léa Martin', 'Paul'], array_column($data['segments'], 'speaker'));
        $this->assertSame(['host', 'guest'], array_column($data['segments'], 'role'));
        $this->assertSame(7, $data['segments'][0]['zuko_user_id']);
        $this->assertSame('Bonjour à tous', $data['segments'][0]['text']);
        $this->assertArrayHasKey('at', $data['segments'][0]);
        $this->assertFalse($data['truncated']);
        $this->assertSame('browser', $data['source']);
        $this->assertSame(1, $data['declined']);
        $this->assertSame([['name' => 'Léa Martin', 'role' => 'host', 'zuko_user_id' => 7], ['name' => 'Paul', 'role' => 'guest', 'zuko_user_id' => null]], $data['consented']);

        $this->assertSame(0, TranscriptLine::query()->count());
        $row = OutboxEvent::query()->where('event', 'transcript.saved')->sole();
        $this->assertNotNull($row->sent_at);
        $this->assertSame([], $row->body()['data']['segments']);
        $this->assertStringNotContainsString('Bonjour', $row->payload);
        $this->assertFalse((bool) $room->fresh()->captions_enabled);
    }

    public function test_turning_captions_off_resets_every_consent(): void
    {
        $room = $this->room();
        [, $hh] = $this->enter($room, 'Awa', true);
        [$guest, $hg] = $this->enter($room, 'Paul');
        $this->action($room, $hh, ['action' => 'captions', 'value' => true]);
        $this->consent($room, $hg, true);

        $this->action($room, $hh, ['action' => 'captions', 'value' => false]);
        $this->assertNull($guest->fresh()->captions_consent);
        $this->action($room, $hh, ['action' => 'captions', 'value' => true]);
        $this->say($room, $hg, 'Encore là ?');
        $this->assertSame(0, Signal::query()->where('type', 'caption')->count());
    }

    public function test_waiting_room_cannot_consent_or_send_lines(): void
    {
        $room = $this->room(['lobby' => true, 'captions_enabled' => true]);
        [$host, $hh] = $this->enter($room, 'Awa', true);
        [$waiting, $hw] = $this->enter($room, 'Paul');
        $this->consent($room, $hw, true)->assertForbidden();
        $waiting->forceFill(['captions_consent' => true])->save();
        $this->say($room, $hw, 'Bonjour');
        $this->assertSame(0, Signal::query()->where('type', 'caption')->count());
    }

    public function test_rooms_not_linked_to_zuko_show_captions_but_keep_nothing(): void
    {
        $room = $this->room();
        [, $hh] = $this->enter($room, 'Awa', true);
        $this->action($room, $hh, ['action' => 'captions', 'value' => true]);
        $this->consent($room, $hh, true);
        $this->say($room, $hh, 'Bonjour');

        $this->assertSame(1, Signal::query()->where('type', 'caption')->count());
        $this->assertSame(0, TranscriptLine::query()->count());
    }

    public function test_unsent_transcripts_are_erased_after_seven_days(): void
    {
        Http::fake(['zuko.fr/*' => Http::response(['message' => 'panne'], 500)]);
        $room = $this->room(['external_ref' => 'zuko-rdv-6']);
        [, $hh] = $this->enter($room, 'Awa', true);
        $this->action($room, $hh, ['action' => 'captions', 'value' => true]);
        $this->consent($room, $hh, true);
        $this->say($room, $hh, 'Ligne envoyée trop tard');
        $room->forceFill(['session_started_at' => now()])->save();
        $this->action($room, $hh, ['action' => 'end']);
        // Une autre réunion jamais terminée (planificateur arrêté) : ses lignes aussi.
        $other = $this->room(['external_ref' => 'zuko-rdv-7']);
        [, $ho] = $this->enter($other, 'Léa', true);
        $this->action($other, $ho, ['action' => 'captions', 'value' => true]);
        $this->consent($other, $ho, true);
        $this->say($other, $ho, 'Reste en base');

        $this->assertStringContainsString('Ligne envoyée trop tard', OutboxEvent::query()->where('event', 'transcript.saved')->sole()->payload);
        $this->artisan('zukomeet:transcriptions')->assertSuccessful();
        $this->assertSame(1, TranscriptLine::query()->count());

        $this->travel(8)->days();
        $this->artisan('zukomeet:transcriptions')->assertSuccessful();
        $this->assertSame(0, TranscriptLine::query()->count());
        $this->assertStringNotContainsString('Ligne envoyée trop tard', OutboxEvent::query()->where('event', 'transcript.saved')->sole()->payload);
        $this->artisan('schedule:list')->expectsOutputToContain('zukomeet:transcriptions');
    }

    public function test_room_page_explains_consent_and_offers_captions(): void
    {
        $room = $this->room(['external_ref' => 'zuko-rdv-9']);
        $page = $this->asZuko()->get('/'.$room->code)->assertOk()
            ->assertSee('Sous-titres et compte rendu')
            ->assertSee('data-captions-switch', false)
            ->assertSee('Votre voix sera transcrite par votre navigateur (Chrome/Edge utilisent un service de reconnaissance de Google). Le texte sera envoyé à l\'organisateur pour un compte rendu.', false)
            ->assertSee('Accepter')->assertSee('Refuser')
            ->assertSee('Afficher les sous-titres');
        $this->flushSession();
        $this->get('/'.$room->code)->assertDontSee('data-captions-switch', false)->assertSee('data-consent', false);
    }
}
