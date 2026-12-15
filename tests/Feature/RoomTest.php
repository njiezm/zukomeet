<?php

namespace Tests\Feature;

use App\Models\Participant;
use App\Models\Room;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoomTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_invites_to_join_and_hides_creation_without_zuko(): void
    {
        $this->get('/')->assertOk()->assertSee('Rejoindre')->assertDontSee('Nouvelle réunion');
    }

    public function test_zuko_user_creates_a_meeting(): void
    {
        $this->asZuko()->get('/')->assertSee('Nouvelle réunion');

        $response = $this->asZuko()->post('/reunions');

        $room = Room::query()->sole();
        $response->assertRedirect('/'.$room->code);
        $this->assertMatchesRegularExpression('/^[a-z]{3}-[a-z]{4}-[a-z]{3}$/', $room->code);
        $this->assertSame(7, (int) $room->host_zuko_user_id);
        $this->asZuko()->get('/')->assertSee($room->code);
    }

    public function test_only_zuko_users_create_meetings(): void
    {
        $this->post('/reunions')->assertForbidden();
        $this->assertSame(0, Room::query()->count());
    }

    public function test_join_by_code_or_pasted_link(): void
    {
        $room = $this->room();

        $this->post('/rejoindre', ['code' => ' '.strtoupper($room->code).' '])->assertRedirect('/'.$room->code);
        $this->post('/rejoindre', ['code' => 'https://meet.zuko.fr/'.$room->code])->assertRedirect('/'.$room->code);
        $this->from('/')->post('/rejoindre', ['code' => 'abc-defg-hij'])->assertRedirect('/')->assertSessionHasErrors('code');
    }

    public function test_room_page_offers_an_invitation_message_and_no_browser_dialogs(): void
    {
        $room = $this->room(['starts_at' => '2026-12-20T10:00:00+01:00']);

        $this->asZuko()->get('/'.$room->code)->assertOk()
            ->assertSee("Message d'invitation", false)
            ->assertSee('data-invite-copy', false)
            ->assertSee('data-ask', false)
            ->assertDontSee("Copier le lien d'invitation", false)
            ->assertSee('"hostName":"Awa Diop"', false)
            ->assertSee('"startsAt":"2026-12-20T', false);

        // Plus aucune fenêtre du navigateur dans les scripts de la salle et du test : modales et toasts seulement.
        foreach (['zukomeet.js', 'zukomeet-orga.js', 'zukomeet-tableau.js', 'zukomeet-enregistrement.js', 'zukomeet-appel.js', 'zukomeet-materiel.js', 'zukomeet-effects.js', 'zukomeet-test.js'] as $file) {
            $script = file_get_contents(public_path('js/'.$file));
            $this->assertDoesNotMatchRegularExpression('/(?<![\w.])(alert|confirm|prompt)\s*\(/', $script, $file);
        }
    }

    public function test_room_page_shows_prejoin_and_config(): void
    {
        $room = $this->room();
        [$p] = $this->enter($room, 'Paul');
        $p->update(['last_seen_at' => now()]);

        $this->get('/'.$room->code)->assertOk()
            ->assertSee('Point hebdo')
            ->assertSee('Organisée par Awa Diop')
            ->assertSee('"present":["Paul"]', false)
            ->assertSee('stun:stun.l.google.com:19302', false)
            ->assertDontSee('Vous organisez');

        $this->asZuko()->get('/'.$room->code)->assertSee('Vous organisez cette réunion.')->assertSee('"isHost":true', false);
    }

    public function test_unknown_room_is_not_found(): void
    {
        $this->get('/abc-defg-hij')->assertNotFound();
        $this->get('/ABC-defg-hij')->assertNotFound();
    }

    public function test_guest_joins_directly_without_lobby(): void
    {
        $room = $this->room();

        $response = $this->postJson("/{$room->code}/rejoindre", ['name' => '  <b>Paul</b>  Martin ', 'audio' => true, 'video' => false])
            ->assertCreated()
            ->assertJsonPath('status', 'admitted')
            ->assertJsonPath('role', 'guest');

        $participant = Participant::query()->sole();
        $this->assertSame('Paul Martin', $participant->name);
        $this->assertSame(hash('sha256', $response->json('token')), $participant->token_hash);
        $this->assertFalse($participant->mediaState()['video']);
    }

    public function test_guest_waits_in_lobby_but_host_enters(): void
    {
        $room = $this->room(['lobby' => true]);

        $this->postJson("/{$room->code}/rejoindre", ['name' => 'Paul'])->assertJsonPath('status', 'waiting');
        $this->asZuko()->postJson("/{$room->code}/rejoindre", ['name' => 'Awa'])
            ->assertJsonPath('status', 'admitted')->assertJsonPath('role', 'host');
    }

    public function test_full_room_refuses_newcomers(): void
    {
        config(['zukomeet.max_participants' => 2]);
        $room = $this->room();
        $this->enter($room, 'Un');
        $this->enter($room, 'Deux');

        $this->postJson("/{$room->code}/rejoindre", ['name' => 'Trois'])->assertStatus(409)->assertJsonPath('full', true);

        // Un départ (plus de nouvelles depuis 15 s) libère une place.
        Participant::query()->where('name', 'Un')->update(['last_seen_at' => now()->subMinute()]);
        $this->postJson("/{$room->code}/rejoindre", ['name' => 'Trois'])->assertCreated();
    }

    public function test_name_is_required(): void
    {
        $room = $this->room();
        $this->postJson("/{$room->code}/rejoindre", ['name' => '<i></i> '])->assertStatus(422);
    }

    public function test_cleanup_command_removes_idle_rooms_and_old_signals(): void
    {
        $old = $this->room();
        $old->forceFill(['last_activity_at' => now()->subDays(40)])->save();
        $planned = $this->room(['starts_at' => now()->addWeek()]);
        $planned->forceFill(['last_activity_at' => now()->subDays(40)])->save();
        $fresh = $this->room();

        $this->artisan('zukomeet:nettoyer')->assertSuccessful();

        $this->assertModelMissing($old);
        $this->assertModelExists($planned);
        $this->assertModelExists($fresh);
    }

    public function test_console_creates_a_room(): void
    {
        $this->artisan('zukomeet:salle', ['titre' => 'Essai'])->assertSuccessful();
        $this->assertSame('Essai', Room::query()->sole()->title);
    }
}
