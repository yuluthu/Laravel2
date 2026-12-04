<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('games', function (Blueprint $table) {
            // Time the clock has actually run, banked at each pause; nudging the clock never changes it.
            $table->unsignedBigInteger('clock_run_ms')->default(0)->after('clock_started_ms');
        });

        Schema::table('game_events', function (Blueprint $table) {
            // The game's run time, in seconds, when the event was recorded. Card timers count from it.
            $table->unsignedInteger('run_second')->default(0)->after('second');
            // Run time, in seconds, when a scorer released a carded player early.
            $table->unsignedInteger('released_second')->nullable()->after('reason');
        });

        // Existing games have only their game time to go on.
        DB::table('games')->update(['clock_run_ms' => DB::raw('clock_elapsed')]);
        DB::table('game_events')->update(['run_second' => DB::raw('minute * 60 + second')]);
    }

    public function down(): void
    {
        Schema::table('game_events', function (Blueprint $table) {
            $table->dropColumn(['run_second', 'released_second']);
        });

        Schema::table('games', function (Blueprint $table) {
            $table->dropColumn('clock_run_ms');
        });
    }
};
