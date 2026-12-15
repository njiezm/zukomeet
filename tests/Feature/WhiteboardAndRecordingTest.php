<?php

namespace Tests\Feature;

use App\Models\BoardStroke;
use App\Models\Participant;
use App\Models\Room;
use App\Models\Signal;
use App\Services\Whiteboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WhiteboardAndRecordingTest extends TestCase
{
    use RefreshDatabase;

    private function stroke(array $overrides = []): array
    {
        return $overrides + ['id' => 'abc123XYZ', 'part' => 0, 'kind' => 'pen', 'color' => '#003366', 'width' => 6, 'points' => [100, 200, 150, 260, 9000, 10000]];
    }

    private function draw(Room $room, array $headers, array $message)
    {
        return $this->sync($room, $headers, ['signals' => [['to' => null, 'type' => 'board', 'payload' => json_encode($message)]]]);
    }

    private function boardSignals(Room $room, array $headers): array
    {
        return collect($this->sync($room, $headers, ['after' => 0])->json('signals'))
            ->where('type', 'board')->map(fn ($s) => json_decode($s['payload'], true))->values()->all();
    }

    private function cohost(Room $room, string $name = 'Marc'): array
    {
        [$p] = Participant::enter($room, $name, 'cohost', false);
        $p->forceFill(['token_hash' => hash('sha256', 'jeton-'.$name)])->save();

        return [$p, ['X-Participant' => $p->public_id, 'X-Participant-Token' => 'jeton-'.$name]];
    }

    /* ---------- Tableau blanc ---------- */

    public function test_strokes_are_checked_kept_and_sent_to_the_others_in_a_form_rebuilt_by_the_server(): void
    {
        $room = $this->room();
        [$a, $ha] = $this->enter($room, 'Awa', true);
        [, $hb] = $this->enter($room, 'Paul');

        $this->draw($room, $ha, ['op' => 'add', 'extra' => '<script>', 'strokes' => [
            $this->stroke(['color' => '#FFC700', 'junk' => 'x']),
            $this->stroke(['part' => 1, 'kind' => 'eraser', 'width' => 24, 'color' => 'javascript:alert(1)', 'points' => [9000, 10000, 9100, 9900]]),
            $this->stroke(['id' => 'texte_01', 'kind' => 'text', 'color' => '#d93025', 'points' => [5000, 5000], 'text' => "  Bonjour\u{0000}\n <b>tous</b> "]),
        ]])->assertOk()->assertJsonPath('board', null);

        $this->assertSame(3, BoardStroke::query()->count());
        $this->assertSame($a->id, BoardStroke::query()->first()->participant_id);

        [$message] = $this->boardSignals($room, $hb);
        $this->assertSame(['op', 'strokes'], array_keys($message));
        $this->assertSame('#ffc700', $message['strokes'][0]['color']);
        $this->assertArrayNotHasKey('junk', $message['strokes'][0]);
        // Gomme : pas de couleur gardée ; texte nettoyé (caractères de contrôle, espaces), jamais interprété.
        $this->assertArrayNotHasKey('color', $message['strokes'][1]);
        $this->assertSame('Bonjour <b>tous</b>', $message['strokes'][2]['text']);

        // Qui arrive en cours de réunion retrouve le dessin, dans l'ordre.
        [, $hc] = $this->enter($room, 'Léa');
        $snapshot = $this->withHeaders($hc)->getJson("/api/salle/{$room->code}/tableau")->assertOk();
        $this->assertSame(['abc123XYZ', 'abc123XYZ', 'texte_01'], array_column($snapshot->json('strokes'), 'id'));
        $this->assertSame([100, 200, 150, 260, 9000, 10000], $snapshot->json('strokes.0.points'));
        $this->assertSame((int) Signal::query()->max('id'), $snapshot->json('after'));
        $this->assertSame(Whiteboard::MAX_PARTS, $snapshot->json('limits.parts'));
    }

    public function test_malformed_strokes_are_refused_whole(): void
    {
        $room = $this->room();
        [, $ha] = $this->enter($room, 'Awa');

        $bad = [
            ['points' => [100, 200, 300]],                          // nombre impair
            ['points' => [100, 200, 10001, 5]],                     // hors du tableau
            ['points' => [100.5, 200, 300, 400]],                   // pas des entiers
            ['points' => [-1, 200, 300, 400]],
            ['points' => ['100', '200']],
            ['points' => array_fill(0, Whiteboard::MAX_VALUES_PER_PART + 2, 5)],
            ['points' => []],
            ['color' => '#ff00ff'],
            ['color' => null],
            ['width' => 0],
            ['width' => Whiteboard::MAX_WIDTH + 1],
            ['width' => '6'],
            ['kind' => 'image'],
            ['id' => 'a b'],
            ['id' => str_repeat('a', 25)],
            ['id' => '<x>'],
            ['part' => -1],
            ['kind' => 'text', 'points' => [10, 10], 'text' => ''],
            ['kind' => 'text', 'points' => [10, 10], 'text' => str_repeat('é', Whiteboard::TEXT_MAX + 1)],
            ['kind' => 'text', 'points' => [10, 10, 20, 20], 'text' => 'Deux points'],
        ];
        foreach ($bad as $i => $override) {
            $this->draw($room, $ha, ['op' => 'add', 'strokes' => [$this->stroke(['id' => 'ok_'.str_pad((string) $i, 4, '0', STR_PAD_LEFT)]), $this->stroke($override + ['part' => 1])]])
                ->assertOk()->assertJsonPath('board.reason', 'invalid');
        }
        $this->draw($room, $ha, ['op' => 'add', 'strokes' => array_fill(0, Whiteboard::MAX_PARTS_PER_MESSAGE + 1, $this->stroke())])->assertJsonPath('board.reason', 'invalid');
        $this->draw($room, $ha, ['op' => 'add', 'strokes' => []])->assertJsonPath('board.reason', 'invalid');
        $this->draw($room, $ha, ['op' => 'erase-all'])->assertJsonPath('board.reason', 'invalid');
        $this->sync($room, $ha, ['signals' => [['to' => null, 'type' => 'board', 'payload' => 'pas du JSON']]])->assertJsonPath('board.reason', 'invalid');

        $this->assertSame(0, BoardStroke::query()->count());
        $this->assertSame(0, Signal::query()->where('type', 'board')->count());

        // Le navigateur apprend quels traits retirer de son écran.
        $this->draw($room, $ha, ['op' => 'add', 'strokes' => [$this->stroke(['id' => 'retire_1', 'color' => 'rouge'])]])
            ->assertJsonPath('board.refused', ['retire_1']);
    }

    public function test_the_board_is_capped_per_room(): void
    {
        $room = $this->room();
        [$a, $ha] = $this->enter($room, 'Awa');
        $rows = [];
        for ($i = 0; $i < Whiteboard::MAX_VALUES / 400; $i++) {
            $rows[] = ['room_id' => $room->id, 'participant_id' => $a->id, 'stroke_key' => 'plein_'.$i, 'part' => 0, 'kind' => 'pen', 'color' => '#003366', 'width' => 3, 'points' => '[]', 'point_count' => 400, 'created_at' => now()];
        }
        foreach (array_chunk($rows, 250) as $chunk) {
            BoardStroke::query()->insert($chunk);
        }

        $this->draw($room, $ha, ['op' => 'add', 'strokes' => [$this->stroke(['id' => 'de_trop'])]])
            ->assertOk()->assertJsonPath('board', ['refused' => ['de_trop'], 'reason' => 'full']);
        $this->assertSame(0, Signal::query()->where('type', 'board')->count());

        // Une autre salle n'est pas concernée ; nombre de morceaux plafonné aussi.
        $other = $this->room();
        [$b, $hb] = $this->enter($other, 'Léa');
        $this->draw($other, $hb, ['op' => 'add', 'strokes' => [$this->stroke()]])->assertJsonPath('board', null);
        BoardStroke::query()->where('room_id', $other->id)->delete();
        $rows = [];
        for ($i = 0; $i < Whiteboard::MAX_PARTS; $i++) {
            $rows[] = ['room_id' => $other->id, 'participant_id' => $b->id, 'stroke_key' => 'petit_'.$i, 'part' => 0, 'kind' => 'pen', 'color' => '#003366', 'width' => 3, 'points' => '[1,1]', 'point_count' => 2, 'created_at' => now()];
        }
        foreach (array_chunk($rows, 250) as $chunk) {
            BoardStroke::query()->insert($chunk);
        }
        $this->draw($other, $hb, ['op' => 'add', 'strokes' => [$this->stroke(['id' => 'encore_1'])]])->assertJsonPath('board.reason', 'full');
    }

    public function test_board_messages_are_rate_limited(): void
    {
        $room = $this->room();
        [, $ha] = $this->enter($room, 'Awa');

        // Au plus quelques messages « board » par échange.
        $signals = [];
        for ($i = 0; $i < Whiteboard::MAX_MESSAGES_PER_SYNC + 3; $i++) {
            $signals[] = ['to' => null, 'type' => 'board', 'payload' => json_encode(['op' => 'add', 'strokes' => [$this->stroke(['id' => 'rafale_'.$i])]])];
        }
        $this->sync($room, $ha, ['signals' => $signals])->assertJsonPath('board.reason', 'rate')
            ->assertJsonPath('board.refused', ['rafale_10', 'rafale_11', 'rafale_12']);
        $this->assertSame(Whiteboard::MAX_MESSAGES_PER_SYNC, BoardStroke::query()->count());

        // Et un nombre de morceaux par minute.
        $sent = Whiteboard::MAX_MESSAGES_PER_SYNC;
        $n = 0;
        while ($sent < Whiteboard::PARTS_PER_MINUTE) {
            $batch = [];
            for ($j = 0; $j < Whiteboard::MAX_PARTS_PER_MESSAGE && $sent < Whiteboard::PARTS_PER_MINUTE; $j++, $sent++) {
                $batch[] = $this->stroke(['id' => 'minute_'.$n, 'part' => $j]);
            }
            $this->draw($room, $ha, ['op' => 'add', 'strokes' => $batch])->assertJsonPath('board', null);
            $n++;
        }
        $this->draw($room, $ha, ['op' => 'add', 'strokes' => [$this->stroke(['id' => 'une_de_trop'])]])->assertJsonPath('board.reason', 'rate');
        $this->assertSame(Whiteboard::PARTS_PER_MINUTE, BoardStroke::query()->count());
    }

    public function test_a_batch_sent_twice_is_kept_and_sent_once(): void
    {
        $room = $this->room();
        [, $ha] = $this->enter($room, 'Awa');
        [, $hb] = $this->enter($room, 'Paul');

        $this->draw($room, $ha, ['op' => 'add', 'strokes' => [$this->stroke()]]);
        $this->draw($room, $ha, ['op' => 'add', 'strokes' => [$this->stroke()]])->assertJsonPath('board', null);

        $this->assertSame(1, BoardStroke::query()->count());
        $this->assertCount(1, $this->boardSignals($room, $hb));
    }

    public function test_undo_removes_only_ones_own_stroke_and_clearing_is_for_organizers(): void
    {
        $room = $this->room();
        [, $hh] = $this->enter($room, 'Awa', true);
        [, $hg] = $this->enter($room, 'Paul');
        [, $hg2] = $this->enter($room, 'Léa');

        $this->draw($room, $hg, ['op' => 'add', 'strokes' => [$this->stroke(['id' => 'paul_001']), $this->stroke(['id' => 'paul_001', 'part' => 1])]]);
        $this->draw($room, $hg2, ['op' => 'add', 'strokes' => [$this->stroke(['id' => 'lea_0001'])]]);

        // Léa ne peut pas annuler le trait de Paul : rien n'est diffusé.
        $this->draw($room, $hg2, ['op' => 'undo', 'id' => 'paul_001'])->assertJsonPath('board', null);
        $this->assertSame(3, BoardStroke::query()->count());

        $this->draw($room, $hg, ['op' => 'undo', 'id' => 'paul_001']);
        $this->assertSame(['lea_0001'], BoardStroke::query()->pluck('stroke_key')->all());
        $this->assertSame(['op' => 'undo', 'id' => 'paul_001'], collect($this->boardSignals($room, $hh))->last());

        // « Tout effacer » : refusé à un invité, accepté de l'organisateur et d'un co-organisateur.
        $this->draw($room, $hg, ['op' => 'clear'])->assertJsonPath('board.reason', 'forbidden');
        $this->assertSame(1, BoardStroke::query()->count());
        $this->draw($room, $hh, ['op' => 'clear'])->assertJsonPath('board', null);
        $this->assertSame(0, BoardStroke::query()->count());
        $this->assertSame(['op' => 'clear'], collect($this->boardSignals($room, $hg))->last());

        [, $hc] = $this->cohost($room);
        $this->draw($room, $hg, ['op' => 'add', 'strokes' => [$this->stroke(['id' => 'paul_002'])]]);
        $this->draw($room, $hc, ['op' => 'clear'])->assertJsonPath('board', null);
        $this->assertSame(0, BoardStroke::query()->count());
    }

    public function test_opening_the_board_is_announced_at_most_every_few_seconds(): void
    {
        $room = $this->room();
        [, $ha] = $this->enter($room, 'Awa');
        [, $hb] = $this->enter($room, 'Paul');

        $this->draw($room, $ha, ['op' => 'open']);
        $this->draw($room, $ha, ['op' => 'open']);
        $signals = collect($this->sync($room, $hb, ['after' => 0])->json('signals'))->where('type', 'board')->values();
        $this->assertCount(1, $signals);
        $this->assertSame('{"op":"open"}', $signals[0]['payload']);
        $this->assertSame('Awa', $signals[0]['name']);

        $this->travel(Whiteboard::OPEN_EVERY_SECONDS + 1)->seconds();
        $this->draw($room, $ha, ['op' => 'open']);
        $this->assertSame(2, Signal::query()->where('type', 'board')->count());
    }

    public function test_the_board_is_closed_to_the_waiting_room_and_strangers(): void
    {
        $room = $this->room(['lobby' => true]);
        [, $hh] = $this->enter($room, 'Awa', true);
        [, $waiting] = $this->enter($room, 'Paul');

        $this->draw($room, $waiting, ['op' => 'add', 'strokes' => [$this->stroke()]])->assertOk();
        $this->assertSame(0, BoardStroke::query()->count());
        $this->withHeaders($waiting)->getJson("/api/salle/{$room->code}/tableau")->assertForbidden();
        $this->flushHeaders()->getJson("/api/salle/{$room->code}/tableau")->assertUnauthorized();

        $other = $this->room();
        [, $ho] = $this->enter($other, 'Léa');
        $this->draw($room, $hh, ['op' => 'add', 'strokes' => [$this->stroke()]]);
        $this->withHeaders($ho)->getJson("/api/salle/{$other->code}/tableau")->assertOk()->assertJsonCount(0, 'strokes');
    }

    public function test_the_board_is_erased_at_the_end_of_the_meeting_and_after_a_few_hours(): void
    {
        $room = $this->room();
        [, $hh] = $this->enter($room, 'Awa', true);
        $room->forceFill(['session_started_at' => now()])->save();
        $this->draw($room, $hh, ['op' => 'add', 'strokes' => [$this->stroke()]]);
        $this->assertSame(1, BoardStroke::query()->count());

        $this->withHeaders($hh)->postJson("/api/salle/{$room->code}/quitter", ['hangup' => true]);
        $this->assertSame(0, BoardStroke::query()->count());

        $other = $this->room();
        [, $ho] = $this->enter($other, 'Léa');
        $this->draw($other, $ho, ['op' => 'add', 'strokes' => [$this->stroke(['id' => 'ancien_1'])]]);
        BoardStroke::query()->update(['created_at' => now()->subHours(Whiteboard::KEEP_HOURS + 1)]);
        $this->travel(1)->minutes();
        $this->draw($other, $ho, ['op' => 'add', 'strokes' => [$this->stroke(['id' => 'recent_1'])]]);

        $this->artisan('zukomeet:tableau')->assertSuccessful();
        $this->assertSame(['recent_1'], BoardStroke::query()->pluck('stroke_key')->all());
    }

    /* ---------- Enregistrement ---------- */

    private function recording(Room $room, array $headers, string $action)
    {
        return $this->withHeaders($headers)->postJson("/api/salle/{$room->code}/enregistrement", ['action' => $action]);
    }

    public function test_only_organizers_record_and_everyone_including_newcomers_sees_it(): void
    {
        $room = $this->room();
        [$host, $hh] = $this->enter($room, 'Awa', true);
        [, $hg] = $this->enter($room, 'Paul');

        $this->recording($room, $hg, 'start')->assertForbidden();
        $this->recording($room, $hh, 'erase')->assertStatus(422);
        $this->sync($room, $hg)->assertJsonPath('recording', null);

        $this->recording($room, $hh, 'start')->assertOk()
            ->assertJsonPath('recording.by', 'Awa')->assertJsonPath('recording.participant', $host->public_id);

        $this->sync($room, $hg)->assertJsonPath('recording.by', 'Awa')->assertJsonPath('recording.participant', $host->public_id);

        // Nouvel arrivant : dès la page (avant d'entrer) et dès son premier échange.
        $this->get('/'.$room->code)->assertOk()->assertSee('"recording":{"by":"Awa"', false);
        [, $hn] = $this->enter($room, 'Léa');
        $this->sync($room, $hn)->assertJsonPath('recording.by', 'Awa');

        // Qui attend en salle d'attente ne voit rien de la réunion.
        $room->forceFill(['lobby' => true])->save();
        [, $hw] = $this->enter($room, 'Zoé');
        $this->sync($room, $hw)->assertJsonPath('recording', null);
    }

    public function test_one_recording_at_a_time_stopped_only_by_its_author(): void
    {
        $room = $this->room();
        [, $hh] = $this->enter($room, 'Awa', true);
        [, $hc] = $this->cohost($room);
        [, $hg] = $this->enter($room, 'Paul');

        $this->recording($room, $hc, 'start')->assertOk()->assertJsonPath('recording.by', 'Marc');
        $this->recording($room, $hc, 'start')->assertOk();
        $this->recording($room, $hh, 'start')->assertStatus(409)->assertJsonPath('recording.by', 'Marc');

        $this->recording($room, $hh, 'stop')->assertOk()->assertJsonPath('recording.by', 'Marc');
        $this->recording($room, $hg, 'stop')->assertOk()->assertJsonPath('recording.by', 'Marc');
        $this->recording($room, $hc, 'stop')->assertOk()->assertJsonPath('recording', null);
        $this->sync($room, $hg)->assertJsonPath('recording', null);
    }

    public function test_recording_state_is_reset_when_its_author_leaves_disappears_or_is_removed(): void
    {
        $room = $this->room(['cohost_zuko_user_ids' => [9]]);
        [$host, $hh] = $this->enter($room, 'Awa', true);
        [$co, $hc] = $this->cohost($room);
        [, $hg] = $this->enter($room, 'Paul');

        // Départ (bouton « Quitter » ou onglet fermé).
        $this->recording($room, $hh, 'start')->assertOk();
        $this->withHeaders($hh)->postJson("/api/salle/{$room->code}/quitter");
        $this->assertNull($room->fresh()->recording_participant_id);
        $this->sync($room, $hg)->assertJsonPath('recording', null);

        // Plus de nouvelles (onglet fermé sans prévenir, réseau coupé).
        $this->recording($room, $hc, 'start')->assertOk();
        $this->travel(20)->seconds();
        $this->sync($room, $hg)->assertJsonPath('recording.by', 'Marc');
        $this->travel(20)->seconds();
        $this->sync($room, $hg)->assertJsonPath('recording', null);
        $this->assertNull($room->fresh()->recording_participant_id);

        // Retiré de la réunion par un autre organisateur.
        $this->recording($room, $hc, 'start')->assertOk();
        [, $hh2] = $this->enter($room, 'Awa', true);
        $this->withHeaders($hh2)->postJson("/api/salle/{$room->code}/action", ['action' => 'remove', 'participant' => $co->public_id])->assertOk();
        $this->sync($room, $hg)->assertJsonPath('recording', null);
    }

    public function test_recording_state_is_reset_at_the_end_of_the_meeting_and_by_the_scheduler(): void
    {
        $room = $this->room();
        [, $hh] = $this->enter($room, 'Awa', true);
        $room->forceFill(['session_started_at' => now()])->save();
        $this->recording($room, $hh, 'start')->assertOk();
        $this->withHeaders($hh)->postJson("/api/salle/{$room->code}/action", ['action' => 'end'])->assertOk();
        $this->assertNull($room->fresh()->recording_by);

        $other = $this->room();
        [, $ho] = $this->enter($other, 'Léa', true);
        $this->recording($other, $ho, 'start')->assertOk();
        $this->travel(5)->minutes();
        $this->artisan('zukomeet:tableau')->assertSuccessful();
        $this->assertNull($other->fresh()->recording_participant_id);
    }

    public function test_recording_never_lasts_more_than_three_hours(): void
    {
        $room = $this->room();
        [, $hh] = $this->enter($room, 'Awa', true);
        [, $hg] = $this->enter($room, 'Paul');
        $this->recording($room, $hh, 'start')->assertOk();

        $this->travel(3)->hours();
        $this->travel(6)->minutes();
        Participant::query()->update(['last_seen_at' => now()]);
        $this->sync($room, $hg)->assertJsonPath('recording', null);
    }

    public function test_room_page_loads_the_board_and_offers_recording_to_organizers_only(): void
    {
        $room = $this->room();

        $this->asZuko()->get('/'.$room->code)->assertOk()
            ->assertSee('js/zukomeet-tableau.js', false)
            ->assertSee('js/zukomeet-enregistrement.js', false)
            ->assertSee('data-board-open', false)
            ->assertSee('data-record-open', false)
            ->assertSee('"board":"http', false)
            ->assertSee('"recording":null', false);

        $this->flushSession()->get('/'.$room->code)->assertOk()->assertSee('data-board-open', false)->assertDontSee('data-record-open', false);
    }
}
