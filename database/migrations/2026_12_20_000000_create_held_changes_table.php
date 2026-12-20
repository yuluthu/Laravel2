<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Changes made offline on a device that didn't know the game had finished, kept for the admins.
        Schema::create('held_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id')->index();
            $table->foreignId('user_id');
            // The last game change the device knew of, which ties together what it made in one spell offline.
            $table->unsignedBigInteger('seen');
            $table->json('data');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('held_changes');
    }
};
