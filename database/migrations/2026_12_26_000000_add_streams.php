<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // YouTube or Twitch links by pitch number; a game's own link is used instead of its pitch's.
        Schema::table('events', fn (Blueprint $table) => $table->json('pitch_streams')->nullable());
        Schema::table('games', fn (Blueprint $table) => $table->string('stream_url', 500)->nullable());
    }

    public function down(): void
    {
        Schema::table('events', fn (Blueprint $table) => $table->dropColumn('pitch_streams'));
        Schema::table('games', fn (Blueprint $table) => $table->dropColumn('stream_url'));
    }
};
