<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\BoardController;
use App\Http\Controllers\ClubsController;
use App\Http\Controllers\TeamsController;
use App\Http\Controllers\EventsController;
use Illuminate\Support\Facades\Route;

Route::get('/board', [BoardController::class, 'show']);

Route::get('/clubs', [ClubsController::class, 'index'])->name('api.clubs.index');
Route::get('/clubs/{club}', [ClubsController::class, 'teams'])->name('api.clubs.show');
Route::get('/events', [EventsController::class, 'index'])->name('api.events.index');
Route::get('/events/{event}', [EventsController::class, 'show'])->name('api.events.show');
Route::get('/events/{event}/stats', [EventsController::class, 'stats'])->name('api.events.stats');
Route::get('/events/{event}/games/{game}', [EventsController::class, 'showGame'])->name('api.events.games.show');

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/admin', [AdminController::class, 'show'])->name('api.admin');
    Route::post('/admin/users', [AdminController::class, 'storeUser'])->name('api.admin.users.store');
    Route::post('/admin/users/{user}/admin', [AdminController::class, 'makeAdmin'])->name('api.admin.users.admin');
    Route::post('/clubs', [ClubsController::class, 'store'])->name('api.clubs.store');
    Route::patch('/clubs/{club}', [ClubsController::class, 'update'])->name('api.clubs.update');
    Route::post('/clubs/{club}/users', [ClubsController::class, 'attachUser'])->name('api.clubs.users.store');
    Route::post('/clubs/{club}/users/{user}/admin', [ClubsController::class, 'assignAdmin'])->name('api.clubs.users.admin');
    Route::delete('/clubs/{club}/users/{user}', [ClubsController::class, 'detachUser'])->name('api.clubs.users.destroy');
    Route::get('/teams', [TeamsController::class, 'index'])->name('api.teams.index');
    Route::post('/teams', [TeamsController::class, 'store'])->name('api.teams.store');
    Route::patch('/teams/{team}', [TeamsController::class, 'update'])->name('api.teams.update');
    Route::delete('/teams/{team}', [TeamsController::class, 'destroy'])->name('api.teams.destroy');
    Route::post('/events', [EventsController::class, 'store'])->name('api.events.store');
    Route::patch('/events/{event}', [EventsController::class, 'update'])->name('api.events.update');
    Route::post('/events/{event}/logo', [EventsController::class, 'updateLogo'])->name('api.events.logo');
    Route::post('/events/{event}/teams', [EventsController::class, 'addTeam'])->name('api.events.teams.store');
    Route::post('/events/{event}/teams/{team}/roster', [EventsController::class, 'storeRoster'])->name('api.events.rosters.store');
    Route::patch('/events/{event}/teams/{team}/roster/{user}', [EventsController::class, 'updateRoster'])->name('api.events.rosters.update');
    Route::delete('/events/{event}/teams/{team}/roster/{user}', [EventsController::class, 'destroyRoster'])->name('api.events.rosters.destroy');
    Route::post('/events/{event}/games', [EventsController::class, 'storeGame'])->name('api.events.games.store');
    Route::post('/events/{event}/games/{game}/events', [EventsController::class, 'storeGameEvent'])->name('api.events.games.events.store');
    Route::patch('/events/{event}/games/{game}/events/{gameEvent}', [EventsController::class, 'updateGameEvent'])->name('api.events.games.events.update');
    Route::post('/events/{event}/games/{game}/events/{gameEvent}/release', [EventsController::class, 'releaseCard'])->name('api.events.games.events.release');
    Route::delete('/events/{event}/games/{game}/events/{gameEvent}',[EventsController::class, 'destroyGameEvent'])->name('api.events.games.events.destroy');
    Route::put('/events/{event}/games/{game}/clock', [EventsController::class, 'updateClock'])->name('api.events.games.clock');
    Route::patch('/events/{event}/games/{game}',[EventsController::class, 'updateGame'])->name('api.events.games.update');
    Route::delete('/events/{event}/games/{game}', [EventsController::class, 'destroyGame'])->name('api.events.games.destroy');
});
