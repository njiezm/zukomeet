<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Liens signés entre ZUKO et ZukoMeet (connexion unique) : HMAC-SHA256 avec la
 * clé partagée ZUKOMEET_SHARED_KEY, valables deux minutes et à usage unique.
 * Même format que les liens signés ZUKO ↔ ZukoMail.
 */
class SignedLink
{
    public const TTL = 120;

    private const MIN_KEY_LENGTH = 32;

    public static function configured(): bool
    {
        return strlen((string) config('zukomeet.zuko.shared_key')) >= self::MIN_KEY_LENGTH;
    }

    /** @return array<string, scalar> */
    public function sign(string $purpose, array $params): array
    {
        if (! self::configured()) {
            throw new \RuntimeException('ZUKOMEET_SHARED_KEY absente ou trop courte (32 caractères minimum).');
        }
        $params += ['expires' => now()->addSeconds(self::TTL)->getTimestamp(), 'nonce' => Str::random(32)];

        return $params + ['signature' => $this->hash($purpose, $params)];
    }

    /** @return array<string, string>|null */
    public function verify(string $purpose, array $query): ?array
    {
        $signature = $query['signature'] ?? null;
        unset($query['signature']);

        if (! self::configured() || ! is_string($signature) || ! is_string($query['nonce'] ?? null)
            || ! hash_equals($this->hash($purpose, $query), $signature)) {
            return null;
        }

        $remaining = (int) ($query['expires'] ?? 0) - now()->getTimestamp();
        if ($remaining < 0 || ! Cache::add("signed-link:{$purpose}:{$query['nonce']}", true, $remaining + 60)) {
            return null;
        }

        return $query;
    }

    private function hash(string $purpose, array $params): string
    {
        ksort($params);

        return hash_hmac('sha256', $purpose."\n".http_build_query($params), (string) config('zukomeet.zuko.shared_key'));
    }
}
