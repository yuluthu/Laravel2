<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // How many timeouts each team gets per game at this event.
        Schema::table('events', function (Blueprint $table) {
            $table->unsignedTinyInteger('timeouts')->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('events', fn (Blueprint $table) => $table->dropColumn('timeouts'));
    }
};
