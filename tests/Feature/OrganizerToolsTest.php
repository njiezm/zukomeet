<?php

namespace Tests\Feature;

use App\Http\Controllers\CalendarController;
use App\Models\Participant;
use App\Models\Room;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Contrat § 9 : salle à l'image du client, fiche client, verrou, micros, présence, note, agenda. */
class OrganizerToolsTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-api-token-0123456789abcdef0123456789';

    private function api(array $payload)
    {
        return $this->withToken(self::TOKEN)->postJson('/api/v1/rooms', $payload + ['host_zuko_user_id' => 7, 'host_name' => 'Léa Martin']);
    }

    private function full(): array
    {
        return [
            'title' => 'Bilan, phase 2 ; suite',
            'external_ref' => 'zuko-rdv-91',
            'starts_at' => '2027-01-12T15:00:00-04:00',
            'ends_at' => '2027-01-12T15:45:00-04:00',
            'branding' => ['company' => 'Boulangerie <b>Dupont</b>', 'logo_url' => 'https://cdn.example.com/logo.png', 'welcome' => "Bienvenue !\nNous arrivons."],
            'context' => [
                'title' => 'Client Dupont SECRET-FICHE',
                'lines' => [['label' => 'Chiffre', 'value' => 'VALEUR-CONFIDENTIELLE'], ['label' => 'Téléphone', 'value' => '0696 00 00 00']],
                'url' => 'https://zuko.fr/clients/12',
            ],
            'next_booking_url' => 'https://zuko.fr/rdv/lea',
            'feedback' => true,
            'locale' => 'en',
        ];
    }

    private function events(string $name): array
    {
        return Http::recorded()->map(fn ($pair) => $pair[0]->data())->filter(fn ($d) => $d['event'] === $name)->values()->all();
    }

    public function test_api_accepts_the_new_fields_and_returns_them(): void
    {
        $code = $this->api($this->full())->assertCreated()
            ->assertJsonPath('branding.company', 'Boulangerie Dupont')
            ->assertJsonPath('branding.logo_url', 'https://cdn.example.com/logo.png')
            ->assertJsonPath('branding.welcome', "Bienvenue !\nNous arrivons.")
            ->assertJsonPath('context.title', 'Client Dupont SECRET-FICHE')
            ->assertJsonPath('context.lines.1.label', 'Téléphone')
            ->assertJsonPath('context.url', 'https://zuko.fr/clients/12')
            ->assertJsonPath('next_booking_url', 'https://zuko.fr/rdv/lea')
            ->assertJsonPath('feedback', true)
            ->assertJsonPath('locale', 'en')
            ->assertJsonPath('locked', false)
            ->json('code');
        $room = Room::query()->where('code', $code)->first();
        $this->assertSame('2027-01-12 19:45:00', $room->ends_at->utc()->format('Y-m-d H:i:s'));

        $this->withToken(self::TOKEN)->getJson('/api/v1/rooms/'.$code)->assertOk()
            ->assertJsonPath('ics_url', url('/'.$code.'/agenda.ics'))
            ->assertJsonPath('context.lines.0.value', 'VALEUR-CONFIDENTIELLE');

        // Même référence, champs absents : gardés ; envoyés à null : effacés.
        $this->api(['title' => 'Autre', 'external_ref' => 'zuko-rdv-91'])->assertOk()
            ->assertJsonPath('branding.company', 'Boulangerie Dupont')->assertJsonPath('feedback', true)->assertJsonPath('locale', 'en');
        $this->api(['external_ref' => 'zuko-rdv-91', 'branding' => null, 'context' => null, 'feedback' => false, 'locale' => 'fr'])->assertOk()
            ->assertJsonPath('branding', null)->assertJsonPath('context', null)->assertJsonPath('feedback', false)->assertJsonPath('locale', 'fr');

        // Sans les nouveaux champs : comme avant.
        $this->api(['title' => 'Simple'])->assertCreated()->assertJsonPath('branding', null)
            ->assertJsonPath('feedback', false)->assertJsonPath('locale', 'fr')->assertJsonPath('ics_url', null);
    }

    public function test_api_rejects_invalid_new_fields(): void
    {
        $bad = [
            'ends_at' => ['starts_at' => '2027-01-12T15:00:00Z', 'ends_at' => '2027-01-12T14:00:00Z'],
            'branding.logo_url' => ['branding' => ['logo_url' => 'http://cdn.example.com/logo.png']],
            'branding.company' => ['branding' => ['company' => str_repeat('a', 81)]],
            'branding.welcome' => ['branding' => ['welcome' => str_repeat('a', 281)]],
            'branding' => ['branding' => ['company' => 'A', 'script' => 'x']],
            'context.title' => ['context' => ['title' => str_repeat('a', 121)]],
            'context.lines' => ['context' => ['lines' => array_fill(0, 9, ['label' => 'a', 'value' => 'b'])]],
            'context.lines.0.label' => ['context' => ['lines' => [['label' => str_repeat('a', 41), 'value' => 'b']]]],
            'context.lines.0.value' => ['context' => ['lines' => [['label' => 'a', 'value' => str_repeat('b', 161)]]]],
            'context.url' => ['context' => ['url' => 'javascript:alert(1)']],
            'next_booking_url' => ['next_booking_url' => 'http://zuko.fr/rdv'],
            'feedback' => ['feedback' => 'peut-être'],
            'locale' => ['locale' => 'de'],
        ];
        foreach ($bad as $field => $payload) {
            $this->api($payload)->assertStatus(422)->assertJsonValidationErrors($field);
        }
        $this->api(['next_booking_url' => 'https://zuko.fr/'.str_repeat('a', 490)])->assertStatus(422)->assertJsonValidationErrors('next_booking_url');
    }

    public function test_room_page_config_and_context_only_for_organizers(): void
    {
        $code = $this->api($this->full())->json('code');
        $room = Room::query()->where('code', $code)->first();

        $this->asZuko()->get('/'.$code)->assertOk()
            ->assertSee('"endsAt":"2027-01-12T', false)
            ->assertSee('"nextBookingUrl":"https:\/\/zuko.fr\/rdv\/lea"', false)
            ->assertSee('"feedback":true', false)
            ->assertSee('"locale":"en"', false)
            ->assertSee('"icsUrl":"'.str_replace('/', '\/', url('/'.$code.'/agenda.ics')).'"', false)
            ->assertSee('"locked":false', false)
            ->assertSee('"context":{', false)
            ->assertSee('SECRET-FICHE')->assertSee('VALEUR-CONFIDENTIELLE')
            ->assertSee('Ouvrir dans ZUKO')->assertSee('data-open-panel="context"', false)
            ->assertSee('Couper tous les micros')->assertSee('data-lock-toggle', false);

        // Invité : ni la fiche, ni ses valeurs, ni les outils de l'organisateur, nulle part dans la page.
        $this->flushSession();
        $guestPage = $this->get('/'.$code)->assertOk()
            ->assertDontSee('SECRET-FICHE')->assertDontSee('VALEUR-CONFIDENTIELLE')->assertDontSee('zuko.fr\/clients', false)->assertDontSee('zuko.fr/clients', false)
            ->assertDontSee('"context"', false)->assertDontSee('Fiche client')->assertDontSee('data-mute-all', false)
            // À l'image du client : logo en https sans référent, texte échappé.
            ->assertSee('src="https://cdn.example.com/logo.png"', false)->assertSee('referrerpolicy="no-referrer"', false)
            ->assertSee('Boulangerie Dupont')->assertDontSee('<b>Dupont', false)
            ->assertSee('Prendre le prochain rendez-vous')->assertSee('data-feedback-form', false);
        $this->assertStringContainsString('"branding":{"company":"Boulangerie Dupont"', $guestPage->getContent());

        // Ni dans les échanges d'un invité.
        [, $guest] = $this->enter($room, 'Paul');
        $sync = $this->sync($room, $guest)->assertOk();
        $this->assertStringNotContainsString('SECRET-FICHE', $sync->getContent());
        $this->assertStringNotContainsString('VALEUR-CONFIDENTIELLE', $sync->getContent());
    }

    public function test_lock_keeps_present_people_and_refuses_newcomers(): void
    {
        $room = $this->room(['lobby' => false]);
        [, $host] = $this->enter($room, 'Awa', true);
        [, $guest] = $this->enter($room, 'Paul');

        $this->withHeaders($guest)->postJson("/api/salle/{$room->code}/action", ['action' => 'lock', 'value' => true])->assertForbidden();
        $this->withHeaders($host)->postJson("/api/salle/{$room->code}/action", ['action' => 'lock', 'value' => true])->assertOk()->assertJsonPath('locked', true);

        // Les présents restent et voient le cadenas.
        $this->sync($room, $guest)->assertOk()->assertJsonPath('locked', true)->assertJsonPath('me.status', 'admitted');
        $this->get('/'.$room->code)->assertSee('"locked":true', false);

        // Nouveaux arrivants refusés avec un message clair ; l'équipe entre toujours.
        $this->postJson("/{$room->code}/rejoindre", ['name' => 'Inconnu'])->assertStatus(423)
            ->assertJsonPath('locked', true)->assertJsonPath('message', fn ($m) => str_starts_with($m, 'La réunion est verrouillée'));
        $this->asZuko()->postJson("/{$room->code}/rejoindre", ['name' => 'Awa'])->assertCreated();
        $this->assertSame(3, $room->participants()->count());

        $this->withHeaders($host)->postJson("/api/salle/{$room->code}/action", ['action' => 'lock', 'value' => false])->assertOk()->assertJsonPath('locked', false);
        $this->flushSession();
        $this->postJson("/{$room->code}/rejoindre", ['name' => 'Inconnu'])->assertCreated();
    }

    public function test_lock_is_lifted_when_the_meeting_ends(): void
    {
        $room = $this->room();
        [, $host] = $this->enter($room, 'Awa', true);
        $room->forceFill(['session_started_at' => now(), 'locked' => true])->save();

        $this->withHeaders($host)->postJson("/api/salle/{$room->code}/action", ['action' => 'end'])->assertOk();
        $this->assertFalse($room->fresh()->locked);
    }

    public function test_mute_all_asks_everyone_but_me(): void
    {
        $room = $this->room(['lobby' => false]);
        [, $host] = $this->enter($room, 'Awa', true);
        [$paul, $guest] = $this->enter($room, 'Paul');
        [$lea, $guest2] = $this->enter($room, 'Léa');
        $lea->forceFill(['media' => ['audio' => false]])->save();
        [, $gone] = $this->enter($room, 'Parti');
        $room->participants()->where('name', 'Parti')->update(['last_seen_at' => now()->subMinutes(5)]);

        $this->withHeaders($guest)->postJson("/api/salle/{$room->code}/action", ['action' => 'mute_all'])->assertForbidden();
        $this->withHeaders($host)->postJson("/api/salle/{$room->code}/action", ['action' => 'mute_all'])->assertOk()
            ->assertJsonPath('muted', 1)->assertJsonPath('asked', 2);

        $signals = $this->sync($room, $guest)->json('signals');
        $this->assertSame(['mute'], array_column($signals, 'type'));
        $this->assertSame('mute', $this->sync($room, $guest2)->json('signals.0.type'));
        $this->assertSame([], array_column($this->sync($room, $host)->json('signals'), 'type'));
    }

    public function test_guest_rates_the_meeting_once(): void
    {
        Http::fake(['zuko.fr/*' => Http::response(['ok' => true])]);
        $room = $this->room(['external_ref' => 'zuko-rdv-5', 'feedback' => true, 'lobby' => false]);
        [, $host] = $this->enter($room, 'Awa', true);
        [$paul, $guest] = $this->enter($room, 'Paul');
        $url = "/api/salle/{$room->code}/avis";

        // Note donnée après le départ, sur l'écran de fin.
        $this->withHeaders($guest)->postJson("/api/salle/{$room->code}/quitter", ['hangup' => true]);
        $this->withHeaders($guest)->postJson($url, ['rating' => 0])->assertStatus(422)->assertJsonValidationErrors('rating');
        $this->withHeaders($guest)->postJson($url, ['rating' => 6])->assertStatus(422);
        $this->withHeaders($guest)->postJson($url, ['rating' => 4, 'comment' => str_repeat('a', 501)])->assertStatus(422)->assertJsonValidationErrors('comment');
        $this->withHeaders($guest)->postJson($url, ['rating' => 4, 'comment' => ' Très <b>clair</b>, merci '])->assertCreated();
        $this->withHeaders($guest)->postJson($url, ['rating' => 5])->assertStatus(409)->assertJsonPath('error', 'already_rated');
        $this->assertSame(1, $room->feedbacks()->count());

        $event = $this->events('feedback.submitted');
        $this->assertCount(1, $event);
        $this->assertSame(['rating' => 4, 'comment' => 'Très clair, merci', 'participant' => ['id' => $paul->id, 'name' => 'Paul']], $event[0]['data']);
        $this->assertSame('guest', $event[0]['participant']['role']);

        // Organisateur, mauvais jeton : refusé.
        $this->withHeaders($host)->postJson($url, ['rating' => 5])->assertForbidden();
        $this->withHeaders(['X-Participant' => $paul->public_id, 'X-Participant-Token' => 'faux'])->postJson($url, ['rating' => 5])->assertUnauthorized();
    }

    public function test_feedback_needs_the_option_and_a_guest_who_came_in(): void
    {
        $room = $this->room(['feedback' => false, 'lobby' => false]);
        [, $guest] = $this->enter($room, 'Paul');
        $this->withHeaders($guest)->postJson("/api/salle/{$room->code}/avis", ['rating' => 5])->assertForbidden();

        $room->forceFill(['feedback' => true, 'lobby' => true])->save();
        [, $waiting] = $this->enter($room, 'Léa');
        $this->withHeaders($waiting)->postJson("/api/salle/{$room->code}/avis", ['rating' => 5])->assertForbidden();
        // Salle non liée à ZUKO : note gardée, rien n'est envoyé.
        $this->withHeaders($guest)->postJson("/api/salle/{$room->code}/avis", ['rating' => 5])->assertCreated();
        Http::assertNothingSent();
    }

    public function test_calendar_file(): void
    {
        $room = $this->room(['title' => 'Bilan, phase 2 ; suite \\ fin', 'starts_at' => '2027-01-12T15:00:00-04:00']);
        $this->get('/'.$this->room()->code.'/agenda.ics')->assertNotFound();

        $response = $this->get('/'.$room->code.'/agenda.ics')->assertOk()
            ->assertHeader('Content-Type', 'text/calendar; charset=utf-8');
        $ics = $response->getContent();
        $this->assertStringStartsWith("BEGIN:VCALENDAR\r\nVERSION:2.0\r\n", $ics);
        $this->assertStringEndsWith("END:VEVENT\r\nEND:VCALENDAR\r\n", $ics);
        $this->assertStringContainsString("\r\nUID:{$room->code}@", $ics);
        $this->assertStringContainsString("\r\nDTSTART:20270112T190000Z\r\n", $ics);
        $this->assertStringContainsString("\r\nDTEND:20270112T200000Z\r\n", $ics); // une heure par défaut
        $this->assertStringContainsString('SUMMARY:Bilan\, phase 2 \; suite \\\\ fin', $ics);
        $this->assertStringContainsString("\r\nURL:".url('/'.$room->code)."\r\n", $ics);
        $unfolded = str_replace("\r\n ", '', $ics);
        $this->assertStringContainsString('DESCRIPTION:Réunion en visio ZUKO Meet.\nPour la rejoindre\, ouvrez ce lien : '.url('/'.$room->code), $unfolded);
        foreach (explode("\r\n", $ics) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line), $line);
            $this->assertTrue(mb_check_encoding($line, 'UTF-8'));
        }
        $this->assertStringNotContainsString("\n", str_replace("\r\n", '', $ics));

        // UID stable ; fin prévue utilisée.
        $room->forceFill(['ends_at' => '2027-01-12T15:30:00-04:00'])->save();
        $again = $this->get('/'.$room->code.'/agenda.ics')->getContent();
        $this->assertStringContainsString("\r\nDTEND:20270112T193000Z\r\n", $again);
        preg_match('/UID:(.+)\r\n/', $ics, $a);
        preg_match('/UID:(.+)\r\n/', $again, $b);
        $this->assertSame($a[1], $b[1]);
    }

    public function test_folding_never_splits_a_character(): void
    {
        $line = 'SUMMARY:'.str_repeat('é', 100);
        $folded = CalendarController::fold($line);
        foreach (explode("\r\n", $folded) as $i => $part) {
            $this->assertLessThanOrEqual(75, strlen($part));
            $this->assertTrue(mb_check_encoding($part, 'UTF-8'));
            if ($i > 0) {
                $this->assertStringStartsWith(' ', $part);
            }
        }
        $this->assertSame($line, str_replace("\r\n ", '', $folded));
    }

    public function test_room_ended_carries_attendance(): void
    {
        $this->freezeSecond();
        Http::fake(['zuko.fr/*' => Http::response(['ok' => true])]);
        $room = $this->room(['external_ref' => 'zuko-rdv-3', 'lobby' => false]);
        $room->forceFill(['session_started_at' => now()])->save();
        [, $host] = $this->enter($room, 'Awa', true);
        $joined = now()->toIso8601String();
        [$paul, $guest] = $this->enter($room, 'Paul');
        $this->travel(5)->minutes();
        $this->sync($room, $host);
        $this->withHeaders($guest)->postJson("/api/salle/{$room->code}/quitter", ['hangup' => true]);
        $paulLeft = now()->toIso8601String();
        $this->travel(1)->minutes();
        $this->withHeaders($host)->postJson("/api/salle/{$room->code}/action", ['action' => 'end'])->assertOk()
            ->assertJsonPath('summary.attendance.1.name', 'Paul');

        $ended = $this->events('room.ended');
        $this->assertCount(1, $ended);
        $data = $ended[0]['data'];
        // Rien de retiré : participants, guests_joined… toujours là.
        $this->assertArrayHasKey('participants', $data);
        $this->assertSame(1, $data['guests_joined']);
        $this->assertSame([
            ['name' => 'Awa', 'role' => 'host', 'joined_at' => $joined, 'left_at' => now()->toIso8601String(), 'seconds' => 360],
            ['name' => 'Paul', 'role' => 'guest', 'joined_at' => $joined, 'left_at' => $paulLeft, 'seconds' => 300],
        ], $data['attendance']);
    }

    public function test_organizer_script_never_injects_html(): void
    {
        // Fenêtres du navigateur : voir RoomTest. Ici : texte du serveur toujours en textContent.
        $this->assertStringNotContainsString('innerHTML', file_get_contents(public_path('js/zukomeet-orga.js')));
    }
}
