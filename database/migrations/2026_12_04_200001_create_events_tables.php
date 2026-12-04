<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('events', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('logo')->nullable();
            $table->integer('event_type');
            $table->date('date_start');
            $table->date('date_end');
            $table->timestamps();
        });

        Schema::create('event_teams', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('event_id');
            $table->unsignedInteger('team_id');
            $table->unsignedTinyInteger('active')->default(1);
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();
        });

        Schema::create('event_rosters', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('event_id');
            $table->unsignedBigInteger('team_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
            // A player can be on only one roster per event.
            $table->unique(['event_id', 'user_id']);
            $table->index(['event_id', 'team_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_rosters');
        Schema::dropIfExists('event_teams');
        Schema::dropIfExists('events');
    }
};
