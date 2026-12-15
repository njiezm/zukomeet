<?php

use App\Http\Controllers\Api\BoardController;
use App\Http\Controllers\Api\CaptionsController;
use App\Http\Controllers\Api\FeedbackController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\PollController;
use App\Http\Controllers\Api\RecordingController;
use App\Http\Controllers\Api\RoomFileController;
use App\Http\Controllers\Api\RoomSyncController;
use App\Http\Controllers\Api\ZukoRoomActionController;
use App\Http\Controllers\Api\ZukoRoomController;
use Illuminate\Support\Facades\Route;

Route::pattern('room', '[a-z]{3}-[a-z]{4}-[a-z]{3}');

// Navigateurs d'une salle (jeton du participant en en-tête, pas de session).
Route::middleware('throttle:meet-sync')->prefix('salle/{room}')->group(function () {
    Route::post('sync', [RoomSyncController::class, 'sync']);
    Route::post('action', [RoomSyncController::class, 'action']);
    Route::post('quitter', [RoomSyncController::class, 'leave']);
    Route::post('notes', [RoomSyncController::class, 'notes']);
});

// Fonctions de la réunion qui ne passent pas par chaque échange (sondage…) : même identification, rythme à part.
Route::middleware('throttle:meet-actions')->prefix('salle/{room}')->group(function () {
    Route::post('sondage', PollController::class);
    Route::post('sous-titres', CaptionsController::class);
    // Note de satisfaction d'un invité, à la fin (une par participant).
    Route::post('avis', FeedbackController::class)->middleware('throttle:meet-feedback');
    Route::get('fichiers', [RoomFileController::class, 'index']);
    Route::get('fichiers/{file}', [RoomFileController::class, 'show'])->whereUuid('file');
    Route::delete('fichiers/{file}', [RoomFileController::class, 'destroy'])->whereUuid('file');
    // Tableau blanc (dessin actuel) et état de l'enregistrement de la réunion.
    Route::get('tableau', BoardController::class);
    Route::post('enregistrement', RecordingController::class);
});
Route::middleware('throttle:meet-files')->post('salle/{room}/fichiers', [RoomFileController::class, 'store']);

// ZUKO (jeton ZUKOMEET_API_TOKEN).
Route::middleware(['zuko.api', 'throttle:120,1'])->prefix('v1')->group(function () {
    Route::post('rooms', [ZukoRoomController::class, 'store']);
    Route::get('rooms/{room}', [ZukoRoomController::class, 'show']);
    // Lien proposé pendant la réunion (« Signer le devis ») : salle désignée par sa référence ZUKO.
    Route::post('rooms/{ref}/actions', ZukoRoomActionController::class)->where('ref', '[A-Za-z0-9][A-Za-z0-9._:-]{0,63}')->middleware('throttle:zuko-actions');
    Route::get('health', HealthController::class);
});
