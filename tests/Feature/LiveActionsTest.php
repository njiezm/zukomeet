<?php

namespace Tests\Feature;

use App\Models\Participant;
use App\Models\Room;
use App\Models\Signal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LiveActionsTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-api-token-0123456789abcdef0123456789';

    private function propose(string $ref, array $body, ?string $token = self::TOKEN)
    {
        $request = $token === null ? $this : $this->withToken($token);

        return $request->postJson("/api/v1/rooms/{$ref}/actions", $body);
    }

    private function zukoRoom(array $attributes = []): Room
    {
        return $this->room($attributes + ['external_ref' => 'zuko-rdv-42', 'lobby' => false]);
    }

    public function test_only_zuko_can_propose_a_link_to_a_known_room(): void
    {
        $this->enter($this->zukoRoom(), 'Client');
        $body = ['label' => 'Signer le devis', 'url' => 'https://zuko.fr/d/abc'];

        $this->propose('zuko-rdv-42', $body, null)->assertUnauthorized();
        $this->propose('zuko-rdv-42', $body, 'mauvais-jeton-0123456789abcdef0123456789')->assertUnauthorized();
        $this->propose('zuko-rdv-404', $body)->assertNotFound()->assertJsonPath('error', 'room_not_found');
        $this->propose('zuko-rdv-42', $body)->assertOk()->assertJsonPath('ok', true);
    }

    public function test_links_must_be_https_on_the_zuko_domain(): void
    {
        $this->zukoRoom();
        foreach ([
            'http://zuko.fr/d/abc',
            'https://zuko.fr.piege.example/d/abc',
            'https://piege.example/zuko.fr',
            'https://user:pass@zuko.fr/d/abc',
            'https://zuko.fr:8443/d/abc',
            'javascript:alert(1)',
            '//zuko.fr/d/abc',
        ] as $url) {
            $this->propose('zuko-rdv-42', ['label' => 'Signer', 'url' => $url])->assertStatus(422)->assertJsonValidationErrors('url');
        }
        $this->propose('zuko-rdv-42', ['label' => str_repeat('x', 41), 'url' => 'https://zuko.fr/d'])->assertStatus(422)->assertJsonValidationErrors('label');
        $this->propose('zuko-rdv-42', ['label' => '   ', 'url' => 'https://zuko.fr/d'])->assertStatus(422);
        $this->propose('zuko-rdv-42', ['label' => 'A', 'url' => 'https://zuko.fr/d', 'icon' => '"><script>'])->assertStatus(422)->assertJsonValidationErrors('icon');
        $this->propose('zuko-rdv-42', ['label' => 'A', 'url' => 'https://ZUKO.fr/d', 'push' => false])->assertOk();
        $this->assertSame(0, Signal::query()->count());
    }

    public function test_guests_present_see_it_and_organizers_see_it_was_sent(): void
    {
        $room = $this->zukoRoom(['actions' => [['label' => 'Créer le devis', 'url' => 'https://zuko.fr/devis']]]);
        [, $host] = $this->enter($room, 'Léa', true);
        [, $guest] = $this->enter($room, 'Client');
        $waitingRoom = $room->participants()->create(['public_id' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'En attente', 'role' => 'guest', 'status' => Participant::WAITING, 'token_hash' => hash('sha256', 'x'), 'last_seen_at' => now()]);
        $afterGuest = (int) Signal::query()->max('id');

        $this->propose('zuko-rdv-42', ['label' => '  Signer   le devis ', 'url' => 'https://zuko.fr/d/abc', 'icon' => 'file-signature'])
            ->assertOk()
            ->assertJsonPath('pushed', true)
            ->assertJsonPath('present', 2)
            ->assertJsonPath('guests', 1)
            ->assertJsonPath('action', ['label' => 'Signer le devis', 'url' => 'https://zuko.fr/d/abc', 'icon' => 'file-signature', 'push' => true]);

        // L'invité : le lien en grand, sans nom d'expéditeur (« L'organisateur vous propose »).
        $signals = $this->sync($room, $guest, ['after' => $afterGuest])->json('signals');
        $this->assertCount(1, $signals);
        $this->assertSame('push', $signals[0]['type']);
        $this->assertNull($signals[0]['from']);
        $this->assertSame(['label' => 'Signer le devis', 'url' => 'https://zuko.fr/d/abc', 'icon' => 'file-signature', 'by' => null], json_decode($signals[0]['payload'], true));
        // … et jamais les autres liens de l'organisateur.
        $this->assertStringNotContainsString('zuko.fr/devis', json_encode($signals));

        // L'organisateur : la liste à jour et « montré aux invités ».
        $this->flushHeaders();
        $signals = $this->sync($room, $host, ['after' => $afterGuest])->json('signals');
        $this->assertCount(1, $signals);
        $this->assertSame('action', $signals[0]['type']);
        $notice = json_decode($signals[0]['payload'], true);
        $this->assertTrue($notice['shown']);
        $this->assertSame(1, $notice['guests']);
        $this->assertSame(['Créer le devis', 'Signer le devis'], array_column($notice['actions'], 'label'));

        // La salle d'attente ne reçoit rien.
        $this->assertSame(0, Signal::query()->where('to_participant_id', $waitingRoom->id)->count());
        // Le lien est gardé pour l'organisateur (menu, écran de fin) et peut être remontré.
        $this->assertSame('Signer le devis', $room->fresh()->organizerActions()[1]['label']);
        $this->flushHeaders();
        $this->withHeaders($host)->postJson("/api/salle/{$room->code}/action", ['action' => 'push', 'index' => 1])->assertOk();
    }

    public function test_link_without_push_only_reaches_organizers(): void
    {
        $room = $this->zukoRoom();
        [, $host] = $this->enter($room, 'Léa', true);
        [, $guest] = $this->enter($room, 'Client');

        $this->propose('zuko-rdv-42', ['label' => 'Fiche client', 'url' => 'https://zuko.fr/clients/9', 'push' => false])
            ->assertOk()->assertJsonPath('pushed', false);

        $this->assertSame([], $this->sync($room, $guest, ['after' => 0])->json('signals'));
        $this->flushHeaders();
        $notice = json_decode($this->sync($room, $host, ['after' => 0])->json('signals.0.payload'), true);
        $this->assertFalse($notice['shown']);
        $this->assertSame('Fiche client', $notice['added']['label']);
    }

    public function test_no_guest_in_the_meeting_gives_409_and_changes_nothing(): void
    {
        $room = $this->zukoRoom();
        $this->propose('zuko-rdv-42', ['label' => 'Signer le devis', 'url' => 'https://zuko.fr/d/abc'])
            ->assertStatus(409)->assertJsonPath('error', 'no_guest')->assertJsonPath('present', 0);

        // Seul l'organisateur est là : toujours personne pour le voir.
        [, $host] = $this->enter($room, 'Léa', true);
        $this->propose('zuko-rdv-42', ['label' => 'Signer le devis', 'url' => 'https://zuko.fr/d/abc', 'push' => true])
            ->assertStatus(409)->assertJsonPath('present', 1)->assertJsonPath('guests', 0);
        $this->assertSame(0, Signal::query()->count());
        $this->assertSame([], $room->fresh()->organizerActions());

        // Sans « push », le lien rejoint le menu de l'organisateur, même salle vide.
        $this->propose('zuko-rdv-42', ['label' => 'Fiche client', 'url' => 'https://zuko.fr/clients/9', 'push' => false])->assertOk();
        $this->assertCount(1, $room->fresh()->organizerActions());
    }

    public function test_same_url_replaces_and_only_six_links_are_kept(): void
    {
        $room = $this->zukoRoom();
        $this->enter($room, 'Client');
        for ($i = 1; $i <= 7; $i++) {
            $this->propose('zuko-rdv-42', ['label' => "Lien {$i}", 'url' => "https://zuko.fr/l/{$i}", 'push' => $i % 2 === 0])->assertOk();
        }
        $this->propose('zuko-rdv-42', ['label' => 'Lien 3 bis', 'url' => 'https://zuko.fr/l/3', 'push' => false])->assertOk();

        $actions = $room->fresh()->organizerActions();
        $this->assertSame(['Lien 2', 'Lien 4', 'Lien 5', 'Lien 6', 'Lien 7', 'Lien 3 bis'], array_column($actions, 'label'));
        $this->assertFalse($actions[5]['push']);
    }

    public function test_browsers_cannot_send_server_notices(): void
    {
        $room = $this->zukoRoom();
        [, $guest] = $this->enter($room, 'Client');
        [, $other] = $this->enter($room, 'Autre');
        $this->sync($room, $guest, ['signals' => [['to' => null, 'type' => 'action', 'payload' => '{"actions":[]}']]])->assertOk();
        $this->assertSame(0, Signal::query()->count());
    }

    public function test_room_page_is_ready_for_links_added_during_the_meeting(): void
    {
        $room = $this->zukoRoom();

        // Invité : le bandeau existe, mais rien des liens de l'organisateur.
        $this->get('/'.$room->code)->assertOk()->assertSee('data-banner', false)->assertDontSee('data-zuko-head', false)->assertDontSee('Et maintenant ?');
        // Organisateur sans lien pour l'instant : menu et écran de fin prêts, cachés.
        $html = $this->asZuko()->get('/'.$room->code)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-zuko-head\s+hidden/', $html);
        $this->assertMatchesRegularExpression('/data-next\s+hidden/', $html);
    }
}
