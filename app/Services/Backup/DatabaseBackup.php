<?php

namespace App\Services\Backup;

use App\Services\Health\Heartbeat;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Sauvegarde de la base, une fois par jour (config zukomeet.backup), même méthode que ZUKO :
 *
 *  - <nom>-AAAA-MM-JJ-HHMMSS.dump.gz.enc : pg_dump (format custom), compressé (gzip) puis chiffré
 *    avec APP_KEY (chiffrement de Laravel : AES-256-CBC + signature) ;
 *  - <nom>-….json : manifeste (tailles, empreintes SHA-256, durée).
 *
 * Mot de passe passé à pg_dump par PGPASSWORD dans l'environnement de son seul processus, jamais en
 * argument. Dossier en 700 hors du web, fichiers en 600. Dump vérifié (taille, en-tête PGDMP).
 * Conservation keep_days jours, seulement après une réussite. Échec : fichiers partiels supprimés,
 * journal et battement « backup_failed » ; la santé passe au rouge au bout de 36 heures.
 *
 * Pas de ZukoMail ni de fichiers déposés ici : ZUKO Meet ne garde que sa base.
 */
class DatabaseBackup
{
    public const EXTENSION = '.dump.gz.enc';

    public function __construct(private readonly Heartbeat $heartbeat) {}

    public function directory(): string
    {
        $path = (string) config('zukomeet.backup.path');
        if ($path === '~' || str_starts_with($path, '~/')) {
            $home = getenv('HOME') ?: ($_SERVER['HOME'] ?? null);
            if ($home) {
                $path = rtrim($home, '/').substr($path, 1);
            }
        }

        return rtrim($path, '/\\');
    }

    /** @return array<string, mixed> le manifeste */
    public function run(): array
    {
        $started = microtime(true);
        $now = now(config('zukomeet.backup.timezone'));
        $base = config('zukomeet.backup.name').'-'.$now->format('Y-m-d-His');
        $created = [];
        $raw = null;

        try {
            $config = $this->connection();
            $dir = $this->prepareDirectory();
            $raw = "{$dir}/{$base}.tmp";
            $this->dump($config, $raw);

            $dumpBytes = (int) filesize($raw);
            $dumpSha = hash_file('sha256', $raw);
            $sealed = Crypt::encryptString(gzencode((string) file_get_contents($raw), 6));

            $created[] = $file = "{$dir}/{$base}".self::EXTENSION;
            if (file_put_contents($file, $sealed) === false) {
                throw new RuntimeException("Écriture impossible : {$file}.");
            }
            @chmod($file, 0600);

            $manifest = [
                'app' => 'zukomeet',
                'base' => $base,
                'created_at' => $now->toIso8601String(),
                'file' => basename($file),
                'bytes' => (int) filesize($file),
                'sha256' => hash_file('sha256', $file),
                'dump_bytes' => $dumpBytes,
                'dump_sha256' => $dumpSha,
                'format' => 'pg_dump --format=custom, gzip, chiffré avec APP_KEY (Laravel Crypt::encryptString)',
                'duration_s' => round(microtime(true) - $started, 1),
            ];
            $created[] = $json = "{$dir}/{$base}.json";
            if (file_put_contents($json, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false) {
                throw new RuntimeException("Écriture du manifeste impossible ({$json}).");
            }
            @chmod($json, 0600);
        } catch (Throwable $e) {
            foreach ($created as $path) {
                @unlink($path);
            }
            $this->fail($e->getMessage());

            throw new RuntimeException($e->getMessage(), 0, $e);
        } finally {
            if ($raw !== null && is_file($raw)) {
                @unlink($raw);
            }
        }

        $this->heartbeat->beat(Heartbeat::BACKUP, ['base' => $base, 'bytes' => $manifest['bytes'], 'duration_s' => $manifest['duration_s']]);
        Log::info('ZUKO Meet : sauvegarde faite', ['base' => $base, 'bytes' => $manifest['bytes']]);
        $manifest['pruned'] = $this->prune($base);

        return $manifest;
    }

    /**
     * Déchiffre et décompresse une sauvegarde vers un fichier .dump (pour pg_restore), après vérification.
     *
     * @return array{file: string, bytes: int, sha256: string, checked: bool}
     */
    public function restore(string $source, string $target): array
    {
        if (! is_file($source)) {
            throw new RuntimeException("Sauvegarde introuvable : {$source}.");
        }

        try {
            $plain = gzdecode(Crypt::decryptString((string) file_get_contents($source)));
        } catch (Throwable $e) {
            throw new RuntimeException('Déchiffrement impossible : la sauvegarde a été faite avec une autre APP_KEY, ou le fichier est abîmé.');
        }
        if (! is_string($plain) || ! str_starts_with($plain, 'PGDMP')) {
            throw new RuntimeException('Le contenu n\'est pas un dump PostgreSQL : fichier abîmé.');
        }

        $manifestFile = substr($source, 0, -strlen(self::EXTENSION)).'.json';
        $manifest = is_file($manifestFile) ? json_decode((string) file_get_contents($manifestFile), true) : null;
        $sha = hash('sha256', $plain);
        if (is_array($manifest) && isset($manifest['dump_sha256']) && ! hash_equals((string) $manifest['dump_sha256'], $sha)) {
            throw new RuntimeException('Empreinte différente de celle du manifeste : fichier abîmé.');
        }

        if (file_put_contents($target, $plain) === false) {
            throw new RuntimeException("Écriture impossible : {$target}.");
        }
        @chmod($target, 0600);

        return ['file' => $target, 'bytes' => strlen($plain), 'sha256' => $sha, 'checked' => is_array($manifest)];
    }

    /**
     * Sauvegardes présentes, de la plus récente à la plus ancienne.
     *
     * @return Collection<int, array{base: string, at: CarbonImmutable, file: string, bytes: int}>
     */
    public function list(): Collection
    {
        $dir = $this->directory();
        if (! is_dir($dir)) {
            return collect();
        }

        return collect(scandir($dir) ?: [])
            ->filter(fn (string $name) => str_ends_with($name, self::EXTENSION) && $this->parse($name)['base'] !== null)
            ->map(fn (string $name) => $this->parse($name) + ['file' => "{$dir}/{$name}", 'bytes' => (int) filesize("{$dir}/{$name}")])
            ->sortByDesc(fn (array $b) => $b['at']->getTimestamp())
            ->values();
    }

    /** Connexion PostgreSQL à sauvegarder ; toute autre base est refusée avec un message clair. */
    private function connection(): array
    {
        $name = config('zukomeet.backup.connection') ?: config('database.default');
        $config = config("database.connections.{$name}");
        if (! is_array($config)) {
            throw new RuntimeException("Connexion « {$name} » introuvable dans config/database.php.");
        }
        $config = (new ConfigurationUrlParser)->parseConfiguration($config);
        $driver = (string) ($config['driver'] ?? '?');
        if ($driver !== 'pgsql') {
            throw new RuntimeException("La sauvegarde ne fonctionne qu'avec PostgreSQL (base actuelle : {$driver}). Rien n'a été sauvegardé.");
        }

        return $config;
    }

    private function prepareDirectory(): string
    {
        $dir = $this->directory();
        $target = self::absolute($dir);
        foreach ([public_path(), storage_path('app/public')] as $web) {
            $web = self::absolute($web);
            if ($target === $web || str_starts_with($target, $web.'/')) {
                throw new RuntimeException("Le dossier des sauvegardes est accessible depuis le web ({$dir}) : choisir un dossier hors de public/.");
            }
        }
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException("Dossier des sauvegardes impossible à créer : {$dir}.");
        }
        @chmod($dir, 0700);
        if (! is_writable($dir)) {
            throw new RuntimeException("Dossier des sauvegardes non accessible en écriture : {$dir}.");
        }

        return $dir;
    }

    private static function absolute(string $path): string
    {
        $path = str_replace(DIRECTORY_SEPARATOR, '/', $path);
        $rest = '';
        while (realpath($path) === false && ($parent = dirname($path)) !== $path) {
            $rest = '/'.basename($path).$rest;
            $path = $parent;
        }

        return rtrim(str_replace(DIRECTORY_SEPARATOR, '/', realpath($path) ?: $path), '/').$rest;
    }

    private function dump(array $config, string $file): void
    {
        $binary = (string) config('zukomeet.backup.pg_dump', 'pg_dump');
        try {
            $version = Process::timeout(30)->run([$binary, '--version']);
            $found = $version->successful();
        } catch (Throwable $e) {
            $found = false;
        }
        if (! $found) {
            throw new RuntimeException("pg_dump est introuvable (« {$binary} »). Indiquez son chemin complet dans ZUKOMEET_BACKUP_PG_DUMP (o2switch : /usr/bin/pg_dump, à vérifier avec « which pg_dump »).");
        }

        $host = is_array($config['host'] ?? null) ? ($config['host'][0] ?? null) : ($config['host'] ?? null);
        $command = array_values(array_filter([
            $binary,
            '--format=custom',
            '--no-password',
            '--file='.$file,
            filled($host) ? '--host='.$host : null,
            filled($config['port'] ?? null) ? '--port='.$config['port'] : null,
            filled($config['username'] ?? null) ? '--username='.$config['username'] : null,
            (string) $config['database'],
        ], fn ($arg) => $arg !== null));

        // Le mot de passe passe par l'environnement du seul processus pg_dump : jamais en ligne de commande (visible dans ps).
        $env = ['PGPASSWORD' => (string) ($config['password'] ?? '')];
        if (filled($config['sslmode'] ?? null)) {
            $env['PGSSLMODE'] = (string) $config['sslmode'];
        }

        $result = Process::timeout((int) config('zukomeet.backup.timeout', 900))->env($env)->run($command);
        if ($result->failed()) {
            throw new RuntimeException(sprintf('pg_dump a échoué (code %s) : %s', $result->exitCode() ?? '?', Str::limit(trim($result->errorOutput()) ?: 'aucun message', 500)));
        }

        clearstatcache(true, $file);
        $bytes = is_file($file) ? (int) filesize($file) : 0;
        $min = (int) config('zukomeet.backup.min_dump_bytes', 1024);
        if ($bytes < $min) {
            throw new RuntimeException("Dump de la base trop petit ({$bytes} octets, minimum {$min}) : sauvegarde jugée ratée.");
        }
        if (file_get_contents($file, false, null, 0, 5) !== 'PGDMP') {
            throw new RuntimeException('Le fichier produit par pg_dump n\'est pas un dump PostgreSQL au format custom.');
        }
    }

    /** Supprime les sauvegardes de plus de keep_days jours, jamais celle qui vient d'être faite. */
    private function prune(string $current): int
    {
        $limit = now()->subDays(max(1, (int) config('zukomeet.backup.keep_days', 14)));
        $dir = $this->directory();
        $deleted = 0;
        foreach (scandir($dir) ?: [] as $name) {
            $parsed = $this->parse($name);
            if ($parsed['base'] !== null && $parsed['base'] !== $current && $parsed['at']->lessThan($limit) && @unlink("{$dir}/{$name}")) {
                $deleted++;
            }
        }

        return $deleted;
    }

    /** @return array{base: ?string, at: ?CarbonImmutable} */
    private function parse(string $name): array
    {
        $pattern = '/^('.preg_quote((string) config('zukomeet.backup.name'), '/').'-(\d{4}-\d{2}-\d{2}-\d{6}))(\.dump\.gz\.enc|\.json)$/';
        if (! preg_match($pattern, $name, $m)) {
            return ['base' => null, 'at' => null];
        }
        $at = CarbonImmutable::createFromFormat('Y-m-d-His', $m[2], config('zukomeet.backup.timezone'));

        return $at === false ? ['base' => null, 'at' => null] : ['base' => $m[1], 'at' => $at];
    }

    private function fail(string $error): void
    {
        Log::error('ZUKO Meet : sauvegarde en échec', ['error' => $error]);
        try {
            $this->heartbeat->beat(Heartbeat::BACKUP_FAILED, ['error' => Str::limit($error, 1000)]);
        } catch (Throwable $e) {
            // Base injoignable : le journal suffit, la santé le signalera.
        }
    }
}
