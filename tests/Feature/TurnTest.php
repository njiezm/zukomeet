<?php

namespace Tests\Feature;

use App\Services\IceServers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class TurnTest extends TestCase
{
    use RefreshDatabase;

    /** Réponse documentée de Metered (GET /api/v1/turn/credentials). */
    private const METERED = [
        ['urls' => 'stun:stun.relay.metered.ca:80'],
        ['urls' => 'turn:global.relay.metered.ca:80', 'username' => 'u1', 'credential' => 'p1'],
        ['urls' => 'turn:global.relay.metered.ca:80?transport=tcp', 'username' => 'u1', 'credential' => 'p1'],
        ['urls' => 'turn:global.relay.metered.ca:443', 'username' => 'u1', 'credential' => 'p1'],
        ['urls' => 'turns:global.relay.metered.ca:443?transport=tcp', 'username' => 'u1', 'credential' => 'p1'],
    ];

    private function metered(): void
    {
        config(['zukomeet.ice.metered_domain' => 'https://monapp.metered.live/', 'zukomeet.ice.metered_api_key' => 'cle-metered']);
    }

    private function staticTurn(): void
    {
        config(['zukomeet.ice.turn' => ['turn:relais.example.test:3478'], 'zukomeet.ice.turn_username' => 'moi', 'zukomeet.ice.turn_credential' => 'secret']);
    }

    public function test_stun_only_without_relay(): void
    {
        $ice = app(IceServers::class);
        $this->assertSame('none', $ice->source());
        $this->assertSame([['urls' => ['stun:stun.l.google.com:19302', 'stun:stun1.l.google.com:19302']]], $ice->forBrowsers());
    }

    public function test_static_relay(): void
    {
        $this->staticTurn();
        $ice = app(IceServers::class);
        $this->assertSame('static', $ice->source());
        $this->assertSame(['turn:relais.example.test:3478'], $ice->forBrowsers()[1]['urls']);
    }

    public function test_metered_servers_replace_static_ones_and_are_cached(): void
    {
        $this->metered();
        $this->staticTurn();
        Http::fake(['monapp.metered.live/*' => Http::response(self::METERED)]);

        $ice = app(IceServers::class);
        $this->assertSame(self::METERED, $ice->forBrowsers());
        $this->assertSame('metered', $ice->source());

        $room = $this->room();
        $this->get('/'.$room->code)->assertOk()->assertSee('turns:global.relay.metered.ca:443?transport=tcp', false)
            ->assertDontSee('relais.example.test');

        // Un seul appel à Metered : la liste est gardée en cache.
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://monapp.metered.live/api/v1/turn/credentials?apiKey=cle-metered');
    }

    public function test_falls_back_to_static_then_stun_when_metered_fails(): void
    {
        Log::spy();
        $this->metered();
        $this->staticTurn();
        Http::fake(['monapp.metered.live/*' => Http::response(['error' => 'Invalid API Key'], 401)]);

        $this->assertSame('static', app(IceServers::class)->source());
        Log::shouldHaveReceived('warning')->once();

        // Pas de nouvel essai pendant quelques minutes, même sans relais fixe.
        config(['zukomeet.ice.turn' => []]);
        $this->assertSame('none', app(IceServers::class)->source());
        Http::assertSentCount(1);

        $room = $this->room();
        $this->get('/'.$room->code)->assertOk()->assertSee('stun:stun.l.google.com:19302', false);
    }

    public function test_unreachable_or_malformed_metered_is_ignored(): void
    {
        $this->metered();
        Http::fake(['*' => Http::sequence()
            ->pushFailedConnection()
            ->push([['urls' => 'javascript:alert(1)'], ['urls' => 'stun:x.example.test:80']])
            ->push(self::METERED)]);
        $this->assertSame('none', app(IceServers::class)->source());

        // Nouvel essai au bout de cinq minutes : réponse sans relais, ignorée.
        $this->travel(6)->minutes();
        $this->assertSame('none', app(IceServers::class)->source());

        $this->travel(6)->minutes();
        $this->assertSame('metered', app(IceServers::class)->source());
        Http::assertSentCount(3);
    }
}
