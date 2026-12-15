<?php

namespace Tests\Feature;

use App\Services\Health\Heartbeat;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HealthTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-api-token-0123456789abcdef0123456789';

    public function test_health_requires_the_token(): void
    {
        $this->getJson('/api/v1/health')->assertUnauthorized();
        $this->withToken('mauvais')->getJson('/api/v1/health')->assertUnauthorized();
    }

    public function test_not_ok_before_the_scheduler_and_the_first_backup(): void
    {
        $this->withToken(self::TOKEN)->getJson('/api/v1/health')->assertOk()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('app', 'zukomeet')
            ->assertJsonPath('db', true)
            ->assertJsonPath('scheduler_last_run_at', null)
            ->assertJsonPath('backup_last_at', null)
            ->assertJsonPath('backup_age_hours', null)
            ->assertJsonPath('turn', 'none')
            ->assertJsonPath('outbox_pending', 0)
            ->assertJsonPath('rooms_active', 0)
            ->assertJsonStructure(['version', 'time']);
    }

    public function test_ok_when_scheduler_and_backup_are_recent(): void
    {
        $this->artisan('zukomeet:battement')->assertSuccessful();
        app(Heartbeat::class)->beat(Heartbeat::BACKUP);
        $room = $this->room();
        $this->enter($room, 'Paul');

        $this->travel(5)->minutes();
        $this->withToken(self::TOKEN)->getJson('/api/v1/health')
            ->assertJsonPath('ok', true)
            ->assertJsonPath('backup_age_hours', 0.1)
            ->assertJsonPath('rooms_active', 0);

        // Planificateur arrêté depuis plus de 10 minutes : alerte.
        $this->travel(6)->minutes();
        $this->withToken(self::TOKEN)->getJson('/api/v1/health')->assertJsonPath('ok', false);
    }

    public function test_old_backup_is_not_ok(): void
    {
        app(Heartbeat::class)->beat(Heartbeat::BACKUP);
        $this->travel(37)->hours();
        $this->artisan('zukomeet:battement');

        $this->withToken(self::TOKEN)->getJson('/api/v1/health')
            ->assertJsonPath('ok', false)
            ->assertJsonPath('backup_age_hours', 37);
    }

    public function test_active_rooms_are_counted(): void
    {
        $this->enter($this->room(), 'Paul');
        $this->enter($room = $this->room(), 'Léa');
        $this->enter($room, 'Awa');

        $this->withToken(self::TOKEN)->getJson('/api/v1/health')->assertJsonPath('rooms_active', 2);
    }

    public function test_the_heartbeat_runs_every_minute(): void
    {
        $events = collect(app(Schedule::class)->events())->map->command->implode("\n");
        $this->assertStringContainsString('zukomeet:battement', $events);
    }
}
