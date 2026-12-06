<?php

use App\Models\Game;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('games', function (Blueprint $table) {
            // Handed out on paper by admins; it never changes, so a written-down code stays valid.
            $table->string('timekeeper_code', 6)->nullable()->after('finished_at');
            // The non-admin who entered the code; only they (and admins) can run the game.
            $table->unsignedBigInteger('timekeeper_id')->nullable()->after('timekeeper_code');
        });

        foreach (DB::table('games')->pluck('id') as $id) {
            DB::table('games')->where('id', $id)->update(['timekeeper_code' => Game::newTimekeeperCode()]);
        }
    }

    public function down(): void
    {
        Schema::table('games', function (Blueprint $table) {
            $table->dropColumn(['timekeeper_code', 'timekeeper_id']);
        });
    }
};
