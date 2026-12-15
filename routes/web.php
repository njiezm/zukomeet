<?php

use App\Http\Controllers\AuthController;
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

Route::pattern('room', '[a-z]{3}-[a-z]{4}-[a-z]{3}');
Route::get('/{room}', [RoomController::class, 'show'])->name('rooms.show');
Route::post('/{room}/rejoindre', [RoomController::class, 'join'])->name('rooms.join')->middleware('throttle:30,1');
