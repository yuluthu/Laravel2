<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('games', function (Blueprint $table) {
            // First time the game clock was started; the fixture is locked after this.
            $table->timestamp('started_at')->nullable()->after('start_time');
            // Clock time banked before the current run, in milliseconds.
            $table->unsignedInteger('clock_elapsed')->default(0)->after('started_at');
            // Unix milliseconds when the clock was last started; null while paused.
            $table->unsignedBigInteger('clock_started_ms')->nullable()->after('clock_elapsed');
        });
    }

    public function down(): void
    {
        Schema::table('games', function (Blueprint $table) {
            $table->dropColumn(['started_at', 'clock_elapsed', 'clock_started_ms']);
        });
    }
};
