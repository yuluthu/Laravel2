<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('games', function (Blueprint $table) {
            // Why an admin should check this game, as a list of sentences; null when there's nothing to check.
            $table->json('attention')->nullable();
        });

        Schema::table('game_events', function (Blueprint $table) {
            // The id the scorer's device gave it, so one sent twice is recognised.
            $table->unsignedBigInteger('client_id')->nullable();
            $table->unique(['game_id', 'client_id']);
        });

        // One row per change to a game's clock or events, so a device that was offline can be told what it missed.
        Schema::create('game_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id')->index();
            $table->foreignId('user_id')->nullable();
            $table->timestamps();
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('game_changes');
        Schema::table('game_events', function (Blueprint $table) {
            $table->dropUnique(['game_id', 'client_id']);
            $table->dropColumn('client_id');
        });
        Schema::table('games', fn (Blueprint $table) => $table->dropColumn('attention'));
    }
};
