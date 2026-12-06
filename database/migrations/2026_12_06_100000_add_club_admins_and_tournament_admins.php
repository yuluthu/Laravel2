<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_tournament_admin')->default(false)->after('is_admin');
        });

        // A club can have several admins, so they move off the clubs table.
        Schema::create('club_admins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('club_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['club_id', 'user_id']);
        });

        foreach (DB::table('clubs')->whereNotNull('admin_id')->get(['id', 'admin_id']) as $club) {
            DB::table('club_admins')->insert([
                'club_id' => $club->id,
                'user_id' => $club->admin_id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        Schema::table('clubs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('admin_id');
        });
    }

    public function down(): void
    {
        Schema::table('clubs', function (Blueprint $table) {
            $table->foreignId('admin_id')->nullable()->after('active')->constrained('users')->nullOnDelete();
        });

        // Only one admin fits back on the club: keep the earliest.
        foreach (DB::table('club_admins')->orderBy('id')->get() as $row) {
            DB::table('clubs')->where('id', $row->club_id)->whereNull('admin_id')->update(['admin_id' => $row->user_id]);
        }

        Schema::dropIfExists('club_admins');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_tournament_admin');
        });
    }
};
