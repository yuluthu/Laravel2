<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->unsignedTinyInteger('pitches')->default(1);
        });

        // One game per pitch per slot is checked in GamesController, not by an index, as slots are a time window.
        Schema::table('games', function (Blueprint $table) {
            $table->unsignedTinyInteger('pitch')->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('games', fn (Blueprint $table) => $table->dropColumn('pitch'));
        Schema::table('events', fn (Blueprint $table) => $table->dropColumn('pitches'));
    }
};
