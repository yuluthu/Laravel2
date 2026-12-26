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
Route::inertia('events', 'events/index')->name('events.index');
Route::get('events/{event}', function (int $event) {
    return inertia('events/show', [
        'eventId' => $event,
    ]);
})->name('events.show');
Route::get('events/{event}/games/{game}', function (int $event, int $game) {
    return inertia('events/game', [
        'eventId' => $event,
        'gameId' => $game,
    ]);
})->name('events.games.show');
Route::get('events/{event}/games/{game}/stream', function (int $event, int $game) {
    return inertia('events/game', [
        'eventId' => $event,
        'gameId' => $game,
        'watching' => true,
    ]);
})->name('events.games.stream');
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
    Route::inertia('notifications', 'notifications')->name('notifications');
    Route::get('admin', function () {
        abort_unless(auth()->user()?->is_admin, 403);

        return inertia('admin/index');
    })->name('admin');
});

require __DIR__.'/settings.php';
