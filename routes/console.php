<?php

use App\Models\Room;
use App\Models\Signal;
use App\Services\Health\Heartbeat;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('zukomeet:salle {titre?} {--attente : salle d\'attente activée}', function (?string $titre = null) {
    $room = Room::open(['title' => $titre, 'lobby' => (bool) $this->option('attente'), 'created_via' => 'console']);
    $this->info('Salle créée : '.$room->url());
    $this->line('Sans organisateur venu de ZUKO, la salle d\'attente ne peut pas être gérée.');
})->purpose('Créer une salle de visio et afficher son lien');

Artisan::command('zukomeet:nettoyer', function () {
    $signals = Signal::query()->where('created_at', '<', now()->subSeconds((int) config('zukomeet.signal_ttl_seconds')))->delete();
    $rooms = Room::query()->where('last_activity_at', '<', now()->subDays((int) config('zukomeet.room_idle_days')))
        ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<', now()))
        ->delete();
    $this->info("{$signals} message(s) de mise en relation et {$rooms} salle(s) inactive(s) supprimés.");
})->purpose('Supprimer les salles inactives et les vieux messages de mise en relation');

Artisan::command('zukomeet:battement', function (Heartbeat $heartbeat) {
    $heartbeat->beat(Heartbeat::SCHEDULER);
})->purpose('Noter le passage du planificateur (lu par la santé, /api/v1/health)');

// Le cron est obligatoire : battement, évènements vers ZUKO, fin des réunions, sauvegarde.
Schedule::command('zukomeet:battement')->everyMinute();
Schedule::command('zukomeet:nettoyer')->daily();
