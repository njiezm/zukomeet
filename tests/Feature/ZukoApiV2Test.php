<?php

namespace Tests\Feature;

use App\Models\Room;
use App\Services\SignedLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ZukoApiV2Test extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-api-token-0123456789abcdef0123456789';

    private function api(array $payload)
    {
        return $this->withToken(self::TOKEN)->postJson('/api/v1/rooms', $payload + ['host_zuko_user_id' => 7, 'host_name' => 'Léa Martin']);
    }

    private function personal(array $payload = [])
    {
        return $this->api($payload + ['title' => 'Salle de Léa', 'slug' => 'lea-martin', 'kind' => 'personal', 'external_ref' => 'zuko-user-7-perso']);
    }

    public function test_personal_room_is_served_at_its_slug(): void
    {
        $response = $this->personal(['cohost_zuko_user_ids' => [9, 9, 12]])->assertCreated()
            ->assertJsonPath('url', url('/p/lea-martin'))
            ->assertJsonPath('slug', 'lea-martin')
            ->assertJsonPath('kind', 'personal')
            ->assertJsonPath('cohost_zuko_user_ids', [9, 12]);

        $this->get('/p/lea-martin')->assertOk()->assertSee('Salle de Léa')->assertSee('"code":"'.$response->json('code').'"', false);
        $this->get('/p/LEA-MARTIN')->assertOk();
        $this->get('/p/inconnue')->assertNotFound();
        // L'adresse par code fonctionne toujours.
        $this->get('/'.$response->json('code'))->assertOk();

        // Même référence : même salle, champs v2 gardés quand ils ne sont pas renvoyés.
        $this->api(['title' => 'Nouveau titre', 'external_ref' => 'zuko-user-7-perso'])->assertOk()
            ->assertJsonPath('code', $response->json('code'))
            ->assertJsonPath('slug', 'lea-martin')
            ->assertJsonPath('cohost_zuko_user_ids', [9, 12]);
    }

    public function test_slug_rules(): void
    {
        $this->personal()->assertCreated();

        // Pris par un autre organisateur.
        $this->withToken(self::TOKEN)->postJson('/api/v1/rooms', ['host_zuko_user_id' => 8, 'slug' => 'lea-martin', 'external_ref' => 'zuko-user-8-perso'])
            ->assertStatus(409)->assertJsonPath('error', 'slug_taken');

        foreach (['test', 'api', 'sante', 'ab', 'Majuscules', '-tiret', 'tiret-', 'a_b', str_repeat('a', 41)] as $slug) {
            $this->api(['slug' => $slug])->assertStatus(422)->assertJsonValidationErrors('slug');
        }

        // Même organisateur, autre salle : l'adresse passe à la nouvelle salle.
        $other = $this->api(['slug' => 'lea-martin', 'external_ref' => 'zuko-project-3'])->assertCreated();
        $this->assertSame($other->json('code'), Room::query()->where('slug', 'lea-martin')->value('code'));
        $this->assertSame(1, Room::query()->whereNotNull('slug')->count());
    }

    public function test_personal_room_always_has_a_lobby_for_guests_but_not_for_the_team(): void
    {
        $room = Room::query()->where('code', $this->personal(['lobby' => false, 'cohost_zuko_user_ids' => [9]])->assertJsonPath('lobby', true)->json('code'))->sole();
        $this->assertTrue($room->lobby);

        $this->postJson("/{$room->code}/rejoindre", ['name' => 'Inconnu'])->assertJsonPath('status', 'waiting')->assertJsonPath('role', 'guest');
        $cohost = $this->asZuko(9, 'Marc')->postJson("/{$room->code}/rejoindre", ['name' => 'Marc'])
            ->assertJsonPath('status', 'admitted')->assertJsonPath('role', 'cohost')->json();
        $this->flushSession();
        $host = $this->asZuko(7, 'Léa Martin')->postJson("/{$room->code}/rejoindre", ['name' => 'Léa'])
            ->assertJsonPath('status', 'admitted')->assertJsonPath('role', 'host')->json();

        // L'organisateur ne peut pas couper la salle d'attente ; l'interrupteur est remplacé par une explication.
        $this->withHeaders(['X-Participant' => $host['id'], 'X-Participant-Token' => $host['token']])
            ->postJson("/api/salle/{$room->code}/action", ['action' => 'lobby', 'value' => false])->assertStatus(422);
        $this->assertTrue($room->fresh()->lobby);
        $this->get('/p/lea-martin')->assertSee('la salle d\'attente reste toujours active', false)->assertDontSee('data-lobby-switch', false);
        $this->flushSession();
        $this->get('/p/lea-martin')->assertSee('Demander à participer');

        // « kind: personal » sans slug : même règle.
        $this->api(['kind' => 'personal', 'lobby' => false, 'external_ref' => 'zuko-user-8-perso'])->assertJsonPath('lobby', true);
        $this->assertNotNull($cohost);
    }

    public function test_cohosts_have_organizer_rights(): void
    {
        $code = $this->api(['lobby' => true, 'cohost_zuko_user_ids' => [9], 'external_ref' => 'zuko-rdv-5'])->json('code');
        $room = Room::query()->where('code', $code)->sole();
        $this->asZuko(9, 'Marc')->get('/'.$code)->assertSee('Vous co-organisez cette réunion.')->assertSee('"role":"cohost"', false);
        $marc = $this->asZuko(9, 'Marc')->postJson("/{$code}/rejoindre", ['name' => 'Marc'])->assertJsonPath('role', 'cohost')->json();
        $this->flushSession();
        $guest = $this->postJson("/{$code}/rejoindre", ['name' => 'Client'])->assertJsonPath('status', 'waiting')->json();
        $marcHeaders = ['X-Participant' => $marc['id'], 'X-Participant-Token' => $marc['token']];

        $this->sync($room, $marcHeaders)->assertJsonPath('waiting.0.name', 'Client');
        $this->withHeaders($marcHeaders)->postJson("/api/salle/{$code}/action", ['action' => 'admit', 'participant' => $guest['id']])->assertOk()
            ->assertJsonPath('participant.status', 'admitted');

        // Un autre utilisateur ZUKO, ni organisateur ni dans l'équipe : invité.
        $this->flushSession();
        $this->asZuko(99, 'Autre')->postJson("/{$code}/rejoindre", ['name' => 'Autre'])->assertJsonPath('status', 'waiting');
    }

    public function test_single_sign_on_to_a_personal_room(): void
    {
        $this->personal();
        $query = app(SignedLink::class)->sign('sso', ['uid' => 7, 'name' => 'Léa Martin', 'room' => 'p/lea-martin']);
        $this->get('/connexion/zuko?'.http_build_query($query))->assertRedirect(url('/p/lea-martin'));

        $this->post('/rejoindre', ['code' => 'https://meet.zuko.fr/p/lea-martin'])->assertRedirect(url('/p/lea-martin'));
    }

    public function test_actions_are_validated_and_only_shown_to_organizers(): void
    {
        $this->api(['actions' => [['label' => 'Devis', 'url' => 'http://zuko.fr/devis']]])->assertStatus(422)->assertJsonValidationErrors('actions.0.url');
        $this->api(['actions' => [['label' => str_repeat('x', 41), 'url' => 'https://zuko.fr']]])->assertStatus(422);
        $this->api(['actions' => array_fill(0, 7, ['label' => 'A', 'url' => 'https://zuko.fr'])])->assertStatus(422);
        $this->api(['actions' => [['label' => 'A', 'url' => 'https://zuko.fr', 'icon' => '"><script>']]])->assertStatus(422);
        $this->api(['events_url' => 'http://zuko.fr/hook'])->assertStatus(422);

        $code = $this->api(['kind' => 'appointment', 'external_ref' => 'zuko-rdv-9', 'actions' => [
            ['label' => 'Créer le devis', 'url' => 'https://zuko.fr/devis/nouveau?rdv=9', 'icon' => 'file-invoice'],
            ['label' => 'Signer le devis', 'url' => 'https://zuko.fr/d/abc', 'push' => true],
        ]])->assertCreated()->assertJsonPath('kind', 'appointment')->json('code');

        $this->asZuko()->get('/'.$code)->assertSee('Créer le devis')->assertSee('fa-file-invoice', false)->assertSee('Montrer aux invités');
        $this->flushSession();
        $this->get('/'.$code)->assertDontSee('Créer le devis')->assertDontSee('zuko.fr/devis', false)->assertSee('"actions":[]', false);
    }

    public function test_organizer_shows_a_push_action_to_guests(): void
    {
        $code = $this->api(['lobby' => false, 'actions' => [
            ['label' => 'Créer le devis', 'url' => 'https://zuko.fr/devis'],
            ['label' => 'Signer le devis', 'url' => 'https://zuko.fr/d/abc', 'push' => true],
        ]])->json('code');
        $room = Room::query()->where('code', $code)->sole();
        [, $host] = $this->enter($room, 'Léa', true);
        [, $guest] = $this->enter($room, 'Client');

        $this->withHeaders($guest)->postJson("/api/salle/{$code}/action", ['action' => 'push', 'index' => 1])->assertForbidden();
        $this->withHeaders($host)->postJson("/api/salle/{$code}/action", ['action' => 'push', 'index' => 0])->assertStatus(422);
        $this->withHeaders($host)->postJson("/api/salle/{$code}/action", ['action' => 'push', 'index' => 1])->assertOk()->assertJsonPath('pushed', 'Signer le devis');

        // Un invité ne peut pas fabriquer un lien affiché chez les autres.
        $this->sync($room, $guest, ['signals' => [['to' => null, 'type' => 'push', 'payload' => '{"url":"https://piege.example"}']]]);

        $signals = $this->sync($room, $guest, ['after' => 0])->json('signals');
        $this->assertCount(1, $signals);
        $this->assertSame('push', $signals[0]['type']);
        $this->assertSame(['label' => 'Signer le devis', 'url' => 'https://zuko.fr/d/abc', 'icon' => 'arrow-up-right-from-square', 'by' => 'Léa'], json_decode($signals[0]['payload'], true));
    }

    public function test_events_use_the_room_events_url_and_kind(): void
    {
        Http::fake(['https://hooks.zuko.test/*' => Http::response(['ok' => true])]);
        $code = $this->api(['lobby' => false, 'kind' => 'event', 'external_ref' => 'zuko-event-3', 'events_url' => 'https://hooks.zuko.test/meet'])->json('code');

        $this->postJson("/{$code}/rejoindre", ['name' => 'Paul'])->assertCreated();

        Http::assertSent(fn (Request $r) => $r->url() === 'https://hooks.zuko.test/meet'
            && $r->data()['room']['kind'] === 'event' && $r->data()['room']['external_ref'] === 'zuko-event-3');
    }
}
