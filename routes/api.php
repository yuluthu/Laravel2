<?php

use App\Http\Controllers\BoardController;
use App\Http\Controllers\ClubsController;
use App\Http\Controllers\TeamsController;
use App\Http\Controllers\TournamentsController;
use Illuminate\Support\Facades\Route;

Route::get('/board', [BoardController::class, 'show']);

Route::get('/clubs', [ClubsController::class, 'index'])->name('api.clubs.index');
Route::get('/clubs/{club}', [ClubsController::class, 'teams'])->name('api.clubs.show');
Route::get('/tournaments', [TournamentsController::class, 'index'])->name('api.tournaments.index');
Route::get('/tournaments/{tournament}', [TournamentsController::class, 'show'])->name('api.tournaments.show');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/clubs', [ClubsController::class, 'store'])->name('api.clubs.store');
    Route::patch('/clubs/{club}', [ClubsController::class, 'update'])->name('api.clubs.update');
    Route::post('/clubs/{club}/users', [ClubsController::class, 'attachUser'])->name('api.clubs.users.store');
    Route::delete('/clubs/{club}/users/{user}', [ClubsController::class, 'detachUser'])->name('api.clubs.users.destroy');
    Route::get('/teams', [TeamsController::class, 'index'])->name('api.teams.index');
    Route::post('/teams', [TeamsController::class, 'store'])->name('api.teams.store');
    Route::patch('/teams/{team}', [TeamsController::class, 'update'])->name('api.teams.update');
    Route::delete('/teams/{team}', [TeamsController::class, 'destroy'])->name('api.teams.destroy');
    Route::post('/tournaments', [TournamentsController::class, 'store'])->name('api.tournaments.store');
    Route::post('/tournaments/{tournament}/logo', [TournamentsController::class, 'updateLogo'])->name('api.tournaments.logo');
    Route::post('/tournaments/{tournament}/teams', [TournamentsController::class, 'addTeam'])->name('api.tournaments.teams.store');
});
