<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_rosters', function (Blueprint $table) {
            $table->unsignedTinyInteger('shirt_number')->nullable()->after('user_id');
            // A number belongs to one player per team per event; nulls don't clash.
            $table->unique(['event_id', 'team_id', 'shirt_number']);
        });

        Schema::table('game_events', function (Blueprint $table) {
            // Kept on the event so it reads the same if the roster changes later.
            $table->unsignedTinyInteger('shirt_number')->nullable()->after('player_id');
            // For a player who isn't on the roster.
            $table->string('player_name')->nullable()->after('shirt_number');
        });
    }

    public function down(): void
    {
        Schema::table('game_events', function (Blueprint $table) {
            $table->dropColumn(['shirt_number', 'player_name']);
        });

        Schema::table('event_rosters', function (Blueprint $table) {
            $table->dropUnique(['event_id', 'team_id', 'shirt_number']);
            $table->dropColumn('shirt_number');
        });
    }
};
