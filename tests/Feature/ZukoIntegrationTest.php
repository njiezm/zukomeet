<?php

namespace Tests\Feature;

use App\Models\Room;
use App\Services\SignedLink;
use App\Support\ZukoUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ZukoIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-api-token-0123456789abcdef0123456789';

    public function test_signed_link_signs_in_once(): void
    {
        $room = $this->room();
        $query = app(SignedLink::class)->sign('sso', ['uid' => 7, 'name' => 'Awa Diop', 'email' => 'awa@example.test', 'room' => $room->code]);

        $this->get('/connexion/zuko?'.http_build_query($query))
            ->assertRedirect('/'.$room->code)
            ->assertSessionHas(ZukoUser::KEY.'.uid', 7);

        // Deuxième usage du même lien : refusé.
        $this->flushSession();
        $this->get('/connexion/zuko?'.http_build_query($query))->assertRedirect('/')->assertSessionMissing(ZukoUser::KEY);
    }

    public function test_tampered_or_expired_links_are_refused(): void
    {
        $links = app(SignedLink::class);
        $query = $links->sign('sso', ['uid' => 7, 'name' => 'Awa']);
        $query['uid'] = 8;
        $this->get('/connexion/zuko?'.http_build_query($query))->assertSessionMissing(ZukoUser::KEY);

        $query = $links->sign('sso', ['uid' => 7, 'name' => 'Awa']);
        $this->travel(3)->minutes();
        $this->get('/connexion/zuko?'.http_build_query($query))->assertSessionMissing(ZukoUser::KEY);
    }

    public function test_logout(): void
    {
        $this->asZuko()->post('/deconnexion')->assertRedirect('/')->assertSessionMissing(ZukoUser::KEY);
    }

    public function test_api_requires_the_token(): void
    {
        $this->postJson('/api/v1/rooms', ['host_zuko_user_id' => 7])->assertUnauthorized();
        $this->withToken('mauvais')->postJson('/api/v1/rooms', ['host_zuko_user_id' => 7])->assertUnauthorized();

        config(['zukomeet.zuko.api_token' => 'court']);
        $this->withToken('court')->postJson('/api/v1/rooms', ['host_zuko_user_id' => 7])->assertUnauthorized();
    }

    public function test_zuko_creates_one_room_per_appointment(): void
    {
        $payload = ['title' => 'RDV Awa / Paul', 'host_zuko_user_id' => 7, 'host_name' => 'Awa Diop', 'starts_at' => '2026-12-20T10:00:00+01:00', 'external_ref' => 'rdv-42'];

        $first = $this->withToken(self::TOKEN)->postJson('/api/v1/rooms', $payload)->assertCreated()
            ->assertJsonPath('lobby', true)
            ->assertJsonPath('external_ref', 'rdv-42');
        $this->assertStringEndsWith('/'.$first->json('code'), $first->json('url'));

        $this->withToken(self::TOKEN)->postJson('/api/v1/rooms', ['title' => 'RDV déplacé'] + $payload)->assertOk()
            ->assertJsonPath('code', $first->json('code'));
        $this->assertSame(1, Room::query()->count());

        $this->withToken(self::TOKEN)->getJson('/api/v1/rooms/'.$first->json('code'))->assertOk()
            ->assertJsonPath('present', 0)->assertJsonPath('waiting', 0);
    }
}
