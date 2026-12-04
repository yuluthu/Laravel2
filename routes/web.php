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
Route::inertia('events', 'tournaments/index')->name('tournaments.index');
Route::get('events/{tournament}', function (int $tournament) {
    return inertia('tournaments/show', [
        'tournamentId' => $tournament,
    ]);
})->name('tournaments.show');
Route::get('events/{tournament}/games/{game}', function (int $tournament, int $game) {
    return inertia('tournaments/game', [
        'tournamentId' => $tournament,
        'gameId' => $game,
    ]);
})->name('tournaments.games.show');
// Old /tournaments links (bookmarks, shared games) keep working.
Route::get('tournaments/{path?}', fn (?string $path = null) => redirect('/events'.($path === null ? '' : "/{$path}"), 301))
    ->where('path', '.*');
Route::get('clubs/{club}/teams', function (int $club) {
    return inertia('clubs/teams', [
        'clubId' => $club,
    ]);
})->name('clubs.teams');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::inertia('dashboard', 'dashboard')->name('dashboard');
    Route::inertia('teams', 'teams/index')->name('teams.index');
    Route::get('admin', function () {
        abort_unless(auth()->user()?->is_admin, 403);

        return inertia('admin/index');
    })->name('admin');
});

require __DIR__.'/settings.php';
