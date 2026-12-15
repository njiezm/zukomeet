<?php

use App\Models\OutboxEvent;
use App\Models\Room;
use App\Models\Signal;
use App\Services\Backup\DatabaseBackup;
use App\Services\Health\Heartbeat;
use App\Services\MeetingLifecycle;
use App\Services\MeetingRecording;
use App\Services\MeetingTranscript;
use App\Services\RoomFiles;
use App\Services\Whiteboard;
use App\Services\ZukoEvents;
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
    // Évènements remis (ou abandonnés) depuis plus de 30 jours.
    OutboxEvent::query()->where(fn ($q) => $q->whereNotNull('sent_at')->orWhereNotNull('failed_at'))
        ->where('updated_at', '<', now()->subDays(30))->delete();
    $this->info("{$signals} message(s) de mise en relation et {$rooms} salle(s) inactive(s) supprimés.");
})->purpose('Supprimer les salles inactives et les vieux messages de mise en relation');

Artisan::command('zukomeet:fichiers', function (RoomFiles $files) {
    $done = $files->purgeExpired();
    if ($done['expired'] + $done['orphans'] > 0) {
        $this->info("{$done['expired']} fichier(s) de réunion de plus de ".config('zukomeet.files.keep_hours')." h et {$done['orphans']} fichier(s) orphelin(s) supprimés.");
    }
})->purpose('Supprimer les fichiers de réunion trop anciens (24 h au plus) et ceux qui n\'ont plus de salle');

Artisan::command('zukomeet:transcriptions', function (MeetingTranscript $transcript) {
    $done = $transcript->purgeExpired();
    if ($done['lines'] + $done['events'] > 0) {
        $this->info("{$done['lines']} ligne(s) de sous-titres et {$done['events']} compte(s) rendu(s) non remis de plus de ".MeetingTranscript::KEEP_DAYS.' jours effacés.');
    }
})->purpose('Effacer les sous-titres gardés depuis plus de 7 jours (jamais envoyés à ZUKO)');

Artisan::command('zukomeet:tableau', function (Whiteboard $board, MeetingRecording $recording) {
    $strokes = $board->purgeExpired();
    $reset = $recording->resetStale();
    if ($strokes + $reset > 0) {
        $this->info("{$strokes} trait(s) de tableau blanc de plus de ".Whiteboard::KEEP_HOURS." h effacé(s), {$reset} enregistrement(s) affiché(s) sans organisateur remis à zéro.");
    }
})->purpose('Effacer les vieux traits du tableau blanc et les états d\'enregistrement abandonnés');

Artisan::command('zukomeet:battement', function (Heartbeat $heartbeat) {
    $heartbeat->beat(Heartbeat::SCHEDULER);
})->purpose('Noter le passage du planificateur (lu par la santé, /api/v1/health)');

Artisan::command('zukomeet:sauvegarder', function (DatabaseBackup $backup) {
    try {
        $manifest = $backup->run();
    } catch (\Throwable $e) {
        $this->error('Sauvegarde en échec : '.$e->getMessage());

        return 1;
    }
    $this->info("Sauvegarde faite : {$backup->directory()}/{$manifest['file']} (".number_format($manifest['bytes'] / 1024, 1, ',', ' ').' Ko).');
    if ($manifest['pruned'] > 0) {
        $this->line("{$manifest['pruned']} ancien(s) fichier(s) supprimé(s).");
    }

    return 0;
})->purpose('Sauvegarder la base (pg_dump, compressé, chiffré avec APP_KEY)');

Artisan::command('zukomeet:restaurer {fichier? : sauvegarde .dump.gz.enc (la plus récente par défaut)} {--sortie= : fichier .dump à écrire}', function (DatabaseBackup $backup) {
    $source = $this->argument('fichier');
    if ($source === null) {
        $source = $backup->list()->first()['file'] ?? null;
        if ($source === null) {
            $this->error('Aucune sauvegarde dans '.$backup->directory().'.');

            return 1;
        }
    } elseif (! is_file($source) && is_file($backup->directory().'/'.$source)) {
        $source = $backup->directory().'/'.$source;
    }
    $target = $this->option('sortie') ?: substr($source, 0, -strlen(DatabaseBackup::EXTENSION)).'.dump';

    try {
        $result = $backup->restore($source, $target);
    } catch (\Throwable $e) {
        $this->error($e->getMessage());

        return 1;
    }
    $this->info("Sauvegarde relue et vérifiée".($result['checked'] ? ' (empreinte du manifeste)' : '')." : {$result['file']}");
    $this->line('Contenu : pg_restore --list '.$result['file'].' | head');
    $this->line('Restaurer dans une base vide (jamais directement en production) :');
    $this->line('  PGPASSWORD=… pg_restore --host=localhost --username=<utilisateur> --dbname=<base_vide> --no-owner --no-privileges --exit-on-error '.$result['file']);
    $this->line('Puis supprimer ce fichier en clair une fois fini.');

    return 0;
})->purpose('Déchiffrer une sauvegarde en fichier .dump pour pg_restore, après vérification');

Artisan::command('zukomeet:evenements', function (MeetingLifecycle $lifecycle, ZukoEvents $events) {
    $watch = $lifecycle->watch();
    $retry = $events->retryDue();
    if (array_sum($watch) + array_sum($retry) > 0) {
        $this->info("{$watch['left']} départ(s) constaté(s), {$watch['ended']} réunion(s) terminée(s), {$retry['sent']} évènement(s) renvoyé(s), {$retry['failed']} en échec.");
    }
})->purpose('Constater départs et fins de réunion, renvoyer à ZUKO les évènements en attente');

// Le cron est obligatoire : battement, évènements vers ZUKO, fin des réunions, sauvegarde.
Schedule::command('zukomeet:battement')->everyMinute();
Schedule::command('zukomeet:evenements')->everyMinute()->withoutOverlapping(5);
Schedule::command('zukomeet:nettoyer')->daily();
Schedule::command('zukomeet:fichiers')->hourly()->withoutOverlapping(30);
Schedule::command('zukomeet:transcriptions')->hourly();
Schedule::command('zukomeet:tableau')->hourly();
Schedule::command('zukomeet:sauvegarder')->dailyAt((string) config('zukomeet.backup.time'))
    ->timezone((string) config('zukomeet.backup.timezone'))->withoutOverlapping(60);
