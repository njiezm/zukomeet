<?php

namespace Tests\Feature;

use App\Services\Backup\DatabaseBackup;
use App\Services\Health\Heartbeat;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class BackupTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('framework/testing/backups-'.getmypid());
        File::deleteDirectory($this->dir);
        config(['zukomeet.backup.path' => $this->dir]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** Fait comme si la base était PostgreSQL, sans y toucher : pg_dump est simulé. */
    private function fakePostgres(string $dump): void
    {
        config([
            'database.connections.pgsql_test' => ['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 5432, 'database' => 'zukomeet', 'username' => 'zm', 'password' => 'mot-de-passe'],
            'zukomeet.backup.connection' => 'pgsql_test',
        ]);
        Process::fake(function (PendingProcess $process) use ($dump) {
            $command = (array) $process->command;
            foreach ($command as $arg) {
                if (str_starts_with($arg, '--file=')) {
                    file_put_contents(substr($arg, 7), $dump);
                }
            }

            return Process::result('pg_dump (PostgreSQL) 16.4');
        });
    }

    public function test_sqlite_is_refused_with_a_clear_message(): void
    {
        $this->artisan('zukomeet:sauvegarder')
            ->expectsOutputToContain('ne fonctionne qu\'avec PostgreSQL (base actuelle : sqlite)')
            ->assertFailed();

        $this->assertNull(app(Heartbeat::class)->at(Heartbeat::BACKUP));
        $this->assertNotNull(app(Heartbeat::class)->at(Heartbeat::BACKUP_FAILED));
    }

    public function test_missing_pg_dump_is_explained(): void
    {
        config([
            'database.connections.pgsql_test' => ['driver' => 'pgsql', 'database' => 'zukomeet'],
            'zukomeet.backup.connection' => 'pgsql_test',
        ]);
        Process::fake(['*' => Process::result(errorOutput: 'not found', exitCode: 127)]);

        $this->artisan('zukomeet:sauvegarder')->expectsOutputToContain('pg_dump est introuvable')->assertFailed();
        $this->assertSame([], glob($this->dir.'/*') ?: []);
    }

    public function test_backup_is_compressed_encrypted_and_readable_again(): void
    {
        $dump = 'PGDMP'.str_repeat("données de la base\n", 200);
        $this->fakePostgres($dump);

        $this->artisan('zukomeet:sauvegarder')->expectsOutputToContain('Sauvegarde faite')->assertSuccessful();

        $files = glob($this->dir.'/zukomeet-*.dump.gz.enc');
        $this->assertCount(1, $files);
        $this->assertFileExists(substr($files[0], 0, -strlen('.dump.gz.enc')).'.json');
        $this->assertStringNotContainsString('données de la base', file_get_contents($files[0]));
        $this->assertSame([], glob($this->dir.'/*.tmp'));

        // Mot de passe jamais en argument, seulement dans l'environnement de pg_dump.
        Process::assertRan(fn (PendingProcess $p) => in_array('--format=custom', (array) $p->command, true)
            && ($p->environment['PGPASSWORD'] ?? null) === 'mot-de-passe'
            && ! str_contains(implode(' ', (array) $p->command), 'mot-de-passe'));

        $this->assertNotNull(app(Heartbeat::class)->at(Heartbeat::BACKUP));
        $this->withToken('test-api-token-0123456789abcdef0123456789')->getJson('/api/v1/health')
            ->assertJsonPath('backup_age_hours', 0);

        $this->artisan('zukomeet:restaurer')->expectsOutputToContain('relue et vérifiée')->assertSuccessful();
        $this->assertSame($dump, file_get_contents(substr($files[0], 0, -strlen('.gz.enc'))));
    }

    public function test_another_key_cannot_read_the_backup(): void
    {
        $this->fakePostgres('PGDMP'.str_repeat('x', 2000));
        $this->artisan('zukomeet:sauvegarder')->assertSuccessful();

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->app->forgetInstance('encrypter');
        \Illuminate\Support\Facades\Crypt::clearResolvedInstances();

        $this->artisan('zukomeet:restaurer')->expectsOutputToContain('autre APP_KEY')->assertFailed();
    }

    public function test_a_too_small_dump_is_a_failure_and_old_backups_are_kept_14_days(): void
    {
        File::ensureDirectoryExists($this->dir);
        $old = now(config('zukomeet.backup.timezone'))->subDays(15)->format('Y-m-d-His');
        $recent = now(config('zukomeet.backup.timezone'))->subDays(13)->format('Y-m-d-His');
        foreach (["zukomeet-{$old}.dump.gz.enc", "zukomeet-{$old}.json", "zukomeet-{$recent}.dump.gz.enc"] as $name) {
            file_put_contents("{$this->dir}/{$name}", 'x');
        }

        $this->fakePostgres('PGDMP');
        $this->artisan('zukomeet:sauvegarder')->expectsOutputToContain('trop petit')->assertFailed();
        $this->assertFileExists("{$this->dir}/zukomeet-{$old}.dump.gz.enc");

        $this->fakePostgres('PGDMP'.str_repeat('x', 2000));
        $this->artisan('zukomeet:sauvegarder')->expectsOutputToContain('2 ancien(s) fichier(s) supprimé(s)')->assertSuccessful();
        $this->assertFileDoesNotExist("{$this->dir}/zukomeet-{$old}.dump.gz.enc");
        $this->assertFileExists("{$this->dir}/zukomeet-{$recent}.dump.gz.enc");
        $this->assertCount(2, app(DatabaseBackup::class)->list());
    }

    public function test_backup_runs_daily(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'zukomeet:sauvegarder'));
        $this->assertNotNull($event);
        $this->assertSame('15 3 * * *', $event->expression);
    }
}
