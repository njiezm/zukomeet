<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\RoomController;
use Illuminate\Support\Facades\Route;

Route::get('/', [HomeController::class, 'index'])->name('home');
Route::post('/rejoindre', [HomeController::class, 'join'])->name('home.join');
Route::view('/hors-ligne', 'offline')->name('offline');
Route::get('/test', [HomeController::class, 'test'])->name('test');

Route::get('/connexion/zuko', [AuthController::class, 'fromZuko'])->name('auth.zuko');
Route::post('/deconnexion', [AuthController::class, 'logout'])->name('auth.logout');

Route::post('/reunions', [RoomController::class, 'store'])->name('rooms.store')->middleware('throttle:20,1');

// Salle personnelle permanente (contrat, § 1) : même page, adresse lisible.
Route::get('/p/{slug}', [RoomController::class, 'showPersonal'])->where('slug', '[A-Za-z0-9](?:[A-Za-z0-9-]{1,38}[A-Za-z0-9])')->name('rooms.personal');

Route::pattern('room', '[a-z]{3}-[a-z]{4}-[a-z]{3}');
Route::get('/{room}', [RoomController::class, 'show'])->name('rooms.show');
// Réunion programmée : fichier pour l'agenda (Outlook, Apple, Google…).
Route::get('/{room}/agenda.ics', CalendarController::class)->name('rooms.ics')->middleware('throttle:30,1');
Route::post('/{room}/rejoindre', [RoomController::class, 'join'])->name('rooms.join')->middleware('throttle:30,1');
