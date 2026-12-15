<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Serveurs donnés aux navigateurs pour se trouver (STUN) et relais pour les réseaux qui bloquent (TURN).
 *
 * Ordre de préférence :
 *  1. Metered (Open Relay) : GET https://{domaine}/api/v1/turn/credentials?apiKey=… renvoie directement
 *     la liste attendue par RTCPeerConnection ([{urls, username?, credential?}, …]) ; gardée en cache
 *     quelques heures ;
 *  2. relais fixe du .env (ZUKOMEET_TURN_URLS, _USERNAME, _CREDENTIAL) ;
 *  3. STUN seul.
 * Metered en panne : journalisé, repli silencieux (jamais d'erreur pour la personne qui entre), et
 * nouvel essai au plus tôt cinq minutes plus tard.
 */
class IceServers
{
    public const CACHE_KEY = 'zukomeet:ice:metered';

    private const RETRY_AFTER_FAILURE = 300;

    private const MAX_SERVERS = 10;

    /** @return list<array{urls: string|list<string>, username?: string, credential?: string}> */
    public function forBrowsers(): array
    {
        return $this->resolve()['servers'];
    }

    /** Relais utilisé : « metered », « static » ou « none » (STUN seul). */
    public function source(): string
    {
        return $this->resolve()['source'];
    }

    public static function meteredConfigured(): bool
    {
        return filled(config('zukomeet.ice.metered_domain')) && filled(config('zukomeet.ice.metered_api_key'));
    }

    /** @return array{source: string, servers: list<array<string, mixed>>} */
    private function resolve(): array
    {
        if (self::meteredConfigured() && ($metered = $this->metered()) !== null) {
            return ['source' => 'metered', 'servers' => $metered];
        }

        $ice = config('zukomeet.ice');
        $servers = [];
        if ($ice['stun'] !== []) {
            $servers[] = ['urls' => $ice['stun']];
        }
        if ($ice['turn'] !== []) {
            $servers[] = ['urls' => $ice['turn'], 'username' => (string) $ice['turn_username'], 'credential' => (string) $ice['turn_credential']];
        }

        return ['source' => $ice['turn'] !== [] ? 'static' : 'none', 'servers' => $servers];
    }

    /** @return list<array<string, mixed>>|null null : Metered n'a pas répondu correctement (dernier essai en échec compris). */
    private function metered(): ?array
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached)) {
            return $cached['servers'] ?? null;
        }

        $servers = $this->fetchMetered();
        $ttl = $servers === null ? self::RETRY_AFTER_FAILURE : max(1, (int) config('zukomeet.ice.metered_cache_hours', 4)) * 3600;
        Cache::put(self::CACHE_KEY, ['servers' => $servers], $ttl);

        return $servers;
    }

    /** @return list<array<string, mixed>>|null */
    private function fetchMetered(): ?array
    {
        $domain = self::domain((string) config('zukomeet.ice.metered_domain'));
        if ($domain === null) {
            Log::warning('ZUKO Meet : ZUKOMEET_TURN_METERED_DOMAIN invalide (attendu : monapp.metered.live).');

            return null;
        }

        try {
            $response = Http::timeout(4)->connectTimeout(3)->acceptJson()
                ->get("https://{$domain}/api/v1/turn/credentials", ['apiKey' => (string) config('zukomeet.ice.metered_api_key')]);
        } catch (Throwable $e) {
            Log::warning('ZUKO Meet : Metered injoignable, relais de repli utilisé.', ['error' => $e->getMessage()]);

            return null;
        }

        $servers = $response->successful() ? self::clean($response->json()) : [];
        if ($servers === []) {
            Log::warning('ZUKO Meet : réponse de Metered inutilisable, relais de repli utilisé.', [
                'status' => $response->status(),
                'error' => is_array($response->json()) ? ($response->json('error') ?? null) : null,
            ]);

            return null;
        }

        return $servers;
    }

    /** « https://monapp.metered.live/ » ou « monapp.metered.live » → « monapp.metered.live ». */
    private static function domain(string $value): ?string
    {
        $value = strtolower(trim(preg_replace('~^https?://~i', '', trim($value)), '/'));

        return preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/', $value) ? $value : null;
    }

    /**
     * Garde seulement des entrées bien formées (stun:, turn:, turns:), sans autre champ.
     *
     * @return list<array<string, mixed>>
     */
    private static function clean(mixed $data): array
    {
        if (! is_array($data) || ! array_is_list($data)) {
            return [];
        }

        $servers = [];
        foreach (array_slice($data, 0, self::MAX_SERVERS) as $entry) {
            $urls = is_array($entry) ? ($entry['urls'] ?? null) : null;
            $urls = is_string($urls) ? [$urls] : (is_array($urls) ? $urls : []);
            $urls = array_values(array_filter($urls, fn ($u) => is_string($u) && preg_match('/^(stun|turns?):[^\s]{3,250}$/', $u)));
            if ($urls === []) {
                continue;
            }
            $server = ['urls' => count($urls) === 1 ? $urls[0] : $urls];
            if (is_string($entry['username'] ?? null) && is_string($entry['credential'] ?? null)) {
                $server['username'] = $entry['username'];
                $server['credential'] = $entry['credential'];
            }
            $servers[] = $server;
        }

        // Une liste sans aucun relais ne sert à rien de plus que le STUN par défaut.
        $hasRelay = collect($servers)->contains(fn ($s) => isset($s['username']) && collect((array) $s['urls'])->contains(fn ($u) => str_starts_with($u, 'turn')));

        return $hasRelay ? $servers : [];
    }
}
