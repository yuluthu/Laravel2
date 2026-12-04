<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('games', function (Blueprint $table) {
            $table->id();
            // Stored as a string; queries compare it with (string) $event.
            $table->string('event_id');
            $table->integer('team_a_id');
            $table->integer('team_b_id');
            $table->dateTime('start_time');
            // First time the game clock was started; the fixture is locked after this.
            $table->timestamp('started_at')->nullable();
            // Clock time banked before the current run, in milliseconds.
            $table->unsignedInteger('clock_elapsed')->default(0);
            // Unix milliseconds when the clock was last started; null while paused.
            $table->unsignedBigInteger('clock_started_ms')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedSmallInteger('team_a_score')->nullable();
            $table->unsignedSmallInteger('team_b_score')->nullable();
            $table->timestamps();
        });

        Schema::create('game_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('player_id')->nullable();
            $table->unsignedInteger('game_id');
            $table->unsignedBigInteger('team_id');
            $table->unsignedInteger('type_id');
            $table->unsignedTinyInteger('minute')->default(0);
            $table->unsignedTinyInteger('second')->default(0);
            $table->unsignedTinyInteger('reverted')->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_events');
        Schema::dropIfExists('games');
    }
};
