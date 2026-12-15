<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OutboxEvent;
use App\Models\Participant;
use App\Services\Health\Heartbeat;
use App\Services\IceServers;
use App\Support\AppVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * État de ZUKO Meet pour la surveillance de ZUKO (contrat, § 3). Toujours 200 quand l'application
 * répond : l'état est dans « ok ». Faux si la base ne répond pas, si le planificateur n'est pas passé
 * depuis 10 minutes (ou jamais), ou si la dernière sauvegarde a plus de 36 heures (ou n'existe pas).
 */
class HealthController extends Controller
{
    public const SCHEDULER_STALE_MINUTES = 10;

    public const BACKUP_STALE_HOURS = 36;

    public function __invoke(Heartbeat $heartbeat, IceServers $ice): JsonResponse
    {
        $db = $this->databaseAnswers();
        $scheduler = $backup = null;
        $outbox = $rooms = 0;

        if ($db) {
            try {
                $scheduler = $heartbeat->at(Heartbeat::SCHEDULER);
                $backup = $heartbeat->at(Heartbeat::BACKUP);
                $outbox = self::outboxPending();
                $rooms = (int) Participant::query()->where('status', Participant::ADMITTED)
                    ->where('last_seen_at', '>=', now()->subSeconds((int) config('zukomeet.presence_seconds')))
                    ->distinct()->count('room_id');
            } catch (Throwable $e) {
                $db = false;
            }
        }

        $backupAge = $backup === null ? null : round(now()->diffInSeconds($backup, true) / 3600, 1);
        $ok = $db
            && $scheduler !== null && $scheduler->gte(now()->subMinutes(self::SCHEDULER_STALE_MINUTES))
            && $backupAge !== null && $backupAge <= self::BACKUP_STALE_HOURS;

        return response()->json([
            'ok' => $ok,
            'app' => 'zukomeet',
            'version' => AppVersion::get(),
            'time' => now()->toIso8601String(),
            'db' => $db,
            'scheduler_last_run_at' => $scheduler?->toIso8601String(),
            'backup_last_at' => $backup?->toIso8601String(),
            'backup_age_hours' => $backupAge,
            'turn' => $this->turn($ice),
            'outbox_pending' => $outbox,
            'rooms_active' => $rooms,
        ]);
    }

    /** Évènements à envoyer à ZUKO, pas encore partis. */
    public static function outboxPending(): int
    {
        return OutboxEvent::query()->pending()->count();
    }

    private function turn(IceServers $ice): string
    {
        try {
            return $ice->source();
        } catch (Throwable $e) {
            return 'none';
        }
    }

    private function databaseAnswers(): bool
    {
        try {
            DB::select('select 1');

            return true;
        } catch (Throwable $e) {
            return false;
        }
    }
}
