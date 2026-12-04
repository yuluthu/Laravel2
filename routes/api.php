<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\BoardController;
use App\Http\Controllers\ClubsController;
use App\Http\Controllers\TeamsController;
use App\Http\Controllers\TournamentsController;
use Illuminate\Support\Facades\Route;

Route::get('/board', [BoardController::class, 'show']);

Route::get('/clubs', [ClubsController::class, 'index'])->name('api.clubs.index');
Route::get('/clubs/{club}', [ClubsController::class, 'teams'])->name('api.clubs.show');
Route::get('/events', [TournamentsController::class, 'index'])->name('api.tournaments.index');
Route::get('/events/{tournament}', [TournamentsController::class, 'show'])->name('api.tournaments.show');
Route::get('/events/{tournament}/stats', [TournamentsController::class, 'stats'])->name('api.tournaments.stats');
Route::get('/events/{tournament}/games/{game}', [TournamentsController::class, 'showGame'])->name('api.tournaments.games.show');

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
    Route::post('/events', [TournamentsController::class, 'store'])->name('api.tournaments.store');
    Route::patch('/events/{tournament}', [TournamentsController::class, 'update'])->name('api.tournaments.update');
    Route::post('/events/{tournament}/logo', [TournamentsController::class, 'updateLogo'])->name('api.tournaments.logo');
    Route::post('/events/{tournament}/teams', [TournamentsController::class, 'addTeam'])->name('api.tournaments.teams.store');
    Route::post('/events/{tournament}/teams/{team}/roster', [TournamentsController::class, 'storeRoster'])->name('api.tournaments.rosters.store');
    Route::delete('/events/{tournament}/teams/{team}/roster/{user}', [TournamentsController::class, 'destroyRoster'])->name('api.tournaments.rosters.destroy');
    Route::post('/events/{tournament}/games', [TournamentsController::class, 'storeGame'])->name('api.tournaments.games.store');
    Route::post('/events/{tournament}/games/{game}/events', [TournamentsController::class, 'storeEvent'])->name('api.tournaments.games.events.store');
    Route::delete('/events/{tournament}/games/{game}/events/{event}', [TournamentsController::class, 'destroyEvent'])->name('api.tournaments.games.events.destroy');
    Route::put('/events/{tournament}/games/{game}/clock', [TournamentsController::class, 'updateClock'])->name('api.tournaments.games.clock');
    Route::patch('/events/{tournament}/games/{game}',[TournamentsController::class, 'updateGame'])->name('api.tournaments.games.update');
    Route::delete('/events/{tournament}/games/{game}', [TournamentsController::class, 'destroyGame'])->name('api.tournaments.games.destroy');
});
