<?php

use App\Models\RefereeTest;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('referee_tests', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->timestamps();
        });

        DB::table('referee_tests')->insert([
            ['id' => RefereeTest::HEAD_REFEREE, 'name' => 'Head referee', 'created_at' => now(), 'updated_at' => now()],
            ['id' => RefereeTest::ASSISTANT_REFEREE, 'name' => 'Assistant referee', 'created_at' => now(), 'updated_at' => now()],
            ['id' => RefereeTest::FLAG_REFEREE, 'name' => 'Flag referee', 'created_at' => now(), 'updated_at' => now()],
        ]);

        // Tests a user says they've passed; nobody checks them.
        Schema::create('user_referee_tests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('referee_test_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'referee_test_id']);
        });

        // Who is scheduled to officiate a game; positions and slot counts live in GameOfficial::POSITIONS.
        Schema::create('game_officials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('position');
            $table->unsignedTinyInteger('slot');
            $table->timestamps();
            $table->unique(['game_id', 'position', 'slot']);
            $table->unique(['game_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_officials');
        Schema::dropIfExists('user_referee_tests');
        Schema::dropIfExists('referee_tests');
    }
};
