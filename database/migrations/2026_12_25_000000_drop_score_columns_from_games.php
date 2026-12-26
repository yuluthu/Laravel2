<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Never used: scores are worked out from the game's events.
        Schema::table('games', fn (Blueprint $table) => $table->dropColumn(['team_a_score', 'team_b_score']));
    }

    public function down(): void
    {
        Schema::table('games', function (Blueprint $table) {
            $table->unsignedSmallInteger('team_a_score')->nullable()->after('finished_at');
            $table->unsignedSmallInteger('team_b_score')->nullable()->after('team_a_score');
        });
    }
};
