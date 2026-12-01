<?php

use App\Http\Controllers\BoardController;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;

Route::get('/', function (BoardController $board) {
    return inertia('welcome', [
        'canRegister' => Features::enabled(Features::registration()),
        'board' => $board->payload(),
    ]);
})->name('home');

Route::inertia('clubs', 'clubs/index')->name('clubs.index');
Route::inertia('tournaments', 'tournaments/index')->name('tournaments.index');
Route::get('tournaments/{tournament}', function (int $tournament) {
    return inertia('tournaments/show', [
        'tournamentId' => $tournament,
    ]);
})->name('tournaments.show');
Route::get('clubs/{club}/teams', function (int $club) {
    return inertia('clubs/teams', [
        'clubId' => $club,
    ]);
})->name('clubs.teams');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::inertia('dashboard', 'dashboard')->name('dashboard');
    Route::inertia('teams', 'teams/index')->name('teams.index');
});

require __DIR__.'/settings.php';
