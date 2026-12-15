<?php

namespace App\Services\Health;

use App\Models\SystemHeartbeat;
use Carbon\CarbonImmutable;

/**
 * Battements des tâches de fond, gardés en base (system_heartbeats) :
 *  - scheduler : noté chaque minute par zukomeet:battement (planificateur) ;
 *  - backup / backup_failed : dernière sauvegarde réussie / en échec (zukomeet:sauvegarder).
 */
class Heartbeat
{
    public const SCHEDULER = 'scheduler';

    public const BACKUP = 'backup';

    public const BACKUP_FAILED = 'backup_failed';

    public function beat(string $name, array $data = []): void
    {
        SystemHeartbeat::query()->updateOrCreate(['name' => $name], ['beat_at' => now(), 'data' => $data ?: null]);
    }

    public function at(string $name): ?CarbonImmutable
    {
        return SystemHeartbeat::query()->where('name', $name)->first()?->beat_at;
    }

    public function data(string $name): array
    {
        return SystemHeartbeat::query()->where('name', $name)->first()?->data ?? [];
    }
}
