<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\BoardController;
use App\Http\Controllers\ClubsController;
use App\Http\Controllers\EventsController;
use App\Http\Controllers\GameOfficialsController;
use App\Http\Controllers\GamesController;
use App\Http\Controllers\NotificationsController;
use App\Http\Controllers\TeamsController;
use Illuminate\Support\Facades\Route;

Route::get('/board', [BoardController::class, 'show']);

Route::get('/clubs', [ClubsController::class, 'index'])->name('api.clubs.index');
Route::get('/clubs/{club}', [ClubsController::class, 'teams'])->name('api.clubs.show');
Route::get('/events', [EventsController::class, 'index'])->name('api.events.index');
Route::get('/events/{event}', [EventsController::class, 'show'])->name('api.events.show');
Route::get('/events/{event}/stats', [EventsController::class, 'stats'])->name('api.events.stats');
Route::get('/events/{event}/games/{game}', [GamesController::class, 'showGame'])->name('api.events.games.show');
Route::get('/events/{event}/games/{game}/officials', [GameOfficialsController::class, 'show'])->name('api.events.games.officials');

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/notifications', [NotificationsController::class, 'index'])->name('api.notifications.index');
    Route::post('/notifications/read', [NotificationsController::class, 'markRead'])->name('api.notifications.read');
    Route::get('/admin', [AdminController::class, 'show'])->name('api.admin');
    Route::post('/admin/users', [AdminController::class, 'storeUser'])->name('api.admin.users.store');
    Route::put('/admin/users/{user}/roles', [AdminController::class, 'updateRoles'])->name('api.admin.users.roles');
    Route::post('/clubs', [ClubsController::class, 'store'])->name('api.clubs.store');
    Route::patch('/clubs/{club}', [ClubsController::class, 'update'])->name('api.clubs.update');
    Route::post('/clubs/{club}/users', [ClubsController::class, 'attachUser'])->name('api.clubs.users.store');
    Route::post('/clubs/{club}/users/{user}/admin', [ClubsController::class, 'assignAdmin'])->name('api.clubs.users.admin');
    Route::delete('/clubs/{club}/users/{user}/admin', [ClubsController::class, 'removeAdmin'])->name('api.clubs.users.admin.destroy');
    Route::delete('/clubs/{club}/users/{user}', [ClubsController::class, 'detachUser'])->name('api.clubs.users.destroy');
    Route::post('/teams', [TeamsController::class, 'store'])->name('api.teams.store');
    Route::patch('/teams/{team}', [TeamsController::class, 'update'])->name('api.teams.update');
    Route::delete('/teams/{team}', [TeamsController::class, 'destroy'])->name('api.teams.destroy');
    Route::post('/events', [EventsController::class, 'store'])->name('api.events.store');
    Route::patch('/events/{event}', [EventsController::class, 'update'])->name('api.events.update');
    Route::post('/events/{event}/admins', [EventsController::class, 'assignAdmin'])->name('api.events.admins.store');
    Route::delete('/events/{event}/admins/{user}', [EventsController::class, 'removeAdmin'])->name('api.events.admins.destroy');
    Route::post('/events/{event}/teams', [EventsController::class, 'addTeam'])->name('api.events.teams.store');
    Route::post('/events/{event}/teams/{team}/roster', [EventsController::class, 'storeRoster'])->name('api.events.rosters.store');
    Route::patch('/events/{event}/teams/{team}/roster/{user}', [EventsController::class, 'updateRoster'])->name('api.events.rosters.update');
    Route::delete('/events/{event}/teams/{team}/roster/{user}', [EventsController::class, 'destroyRoster'])->name('api.events.rosters.destroy');
    Route::post('/events/{event}/games', [GamesController::class, 'storeGame'])->name('api.events.games.store');
    Route::post('/events/{event}/games/{game}/events', [GamesController::class, 'storeGameEvent'])->name('api.events.games.events.store');
    Route::patch('/events/{event}/games/{game}/events/{gameEvent}', [GamesController::class, 'updateGameEvent'])->name('api.events.games.events.update');
    Route::post('/events/{event}/games/{game}/events/{gameEvent}/release', [GamesController::class, 'releaseCard'])->name('api.events.games.events.release');
    Route::delete('/events/{event}/games/{game}/events/{gameEvent}', [GamesController::class, 'destroyGameEvent'])->name('api.events.games.events.destroy');
    // Five tries a minute, so nobody can guess a code.
    Route::post('/events/{event}/games/{game}/timekeeper', [GamesController::class, 'claimTimekeeper'])->middleware('throttle:5,1')->name('api.events.games.timekeeper.store');
    Route::delete('/events/{event}/games/{game}/timekeeper', [GamesController::class, 'unlockTimekeeper'])->name('api.events.games.timekeeper.destroy');
    Route::delete('/events/{event}/games/{game}/attention', [GamesController::class, 'clearAttention'])->name('api.events.games.attention.destroy');
    Route::put('/events/{event}/games/{game}/clock', [GamesController::class, 'updateClock'])->name('api.events.games.clock');
    Route::put('/events/{event}/games/{game}/stream', [GamesController::class, 'updateStream'])->name('api.events.games.stream');
    Route::patch('/events/{event}/games/{game}', [GamesController::class, 'updateGame'])->name('api.events.games.update');
    Route::get('/events/{event}/officials', [GameOfficialsController::class, 'forEvent'])->name('api.events.officials');
    Route::put('/events/{event}/games/{game}/officials/{position}/{slot}', [GameOfficialsController::class, 'update'])->name('api.events.games.officials.update');
    Route::delete('/events/{event}/games/{game}/officials/{position}/{slot}', [GameOfficialsController::class, 'destroy'])->name('api.events.games.officials.destroy');
    Route::delete('/events/{event}/games/{game}', [GamesController::class, 'destroyGame'])->name('api.events.games.destroy');
});
