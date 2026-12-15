<?php

namespace Tests;

use App\Models\Participant;
use App\Models\Room;
use App\Support\ZukoUser;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Jamais d'appel réel à ZUKO ou à Metered pendant les tests.
        Http::preventStrayRequests();
    }

    /** Personne connectée depuis ZUKO. */
    protected function asZuko(int $uid = 7, string $name = 'Awa Diop'): static
    {
        return $this->withSession([ZukoUser::KEY => ['uid' => $uid, 'name' => $name, 'email' => 'awa@example.test']]);
    }

    protected function room(array $attributes = []): Room
    {
        return Room::open($attributes + ['title' => 'Point hebdo', 'host_zuko_user_id' => 7, 'host_name' => 'Awa Diop']);
    }

    /** @return array{0: Participant, 1: array<string, string>} le participant et ses en-têtes */
    protected function enter(Room $room, string $name, bool $host = false): array
    {
        [$participant, $token] = Participant::enter($room, $name, $host, false);

        return [$participant, ['X-Participant' => $participant->public_id, 'X-Participant-Token' => $token]];
    }

    protected function sync(Room $room, array $headers, array $body = [])
    {
        return $this->withHeaders($headers)->postJson("/api/salle/{$room->code}/sync", $body);
    }
}
