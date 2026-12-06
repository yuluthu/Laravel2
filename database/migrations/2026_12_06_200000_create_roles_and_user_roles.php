<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->timestamps();
        });

        DB::table('roles')->insert([
            ['id' => Role::SITE_ADMIN, 'name' => 'Site admin', 'created_at' => now(), 'updated_at' => now()],
            ['id' => Role::EVENT_ADMIN, 'name' => 'Event admin', 'created_at' => now(), 'updated_at' => now()],
            ['id' => Role::CLUB_ADMIN, 'name' => 'Club admin', 'created_at' => now(), 'updated_at' => now()],
        ]);

        // A role with no club or event covers everything; with one, only that club or event.
        Schema::create('user_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->foreignId('club_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'role_id', 'club_id', 'event_id']);
        });

        $rows = [];

        foreach (DB::table('users')->where('is_admin', true)->pluck('id') as $id) {
            $rows[] = ['user_id' => $id, 'role_id' => Role::SITE_ADMIN, 'club_id' => null];
        }

        foreach (DB::table('clubs')->whereNotNull('admin_id')->get(['id', 'admin_id']) as $club) {
            $rows[] = ['user_id' => $club->admin_id, 'role_id' => Role::CLUB_ADMIN, 'club_id' => $club->id];
        }

        foreach ($rows as $row) {
            DB::table('user_roles')->insert($row + ['event_id' => null, 'created_at' => now(), 'updated_at' => now()]);
        }

        Schema::table('clubs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('admin_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_admin');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_admin')->default(false);
        });

        Schema::table('clubs', function (Blueprint $table) {
            $table->foreignId('admin_id')->nullable()->after('active')->constrained('users')->nullOnDelete();
        });

        DB::table('users')
            ->whereIn('id', DB::table('user_roles')->where('role_id', Role::SITE_ADMIN)->whereNull('club_id')->whereNull('event_id')->select('user_id'))
            ->update(['is_admin' => true]);

        // Only one admin fits back on a club: keep the earliest.
        foreach (DB::table('user_roles')->where('role_id', Role::CLUB_ADMIN)->whereNotNull('club_id')->orderBy('id')->get() as $row) {
            DB::table('clubs')->where('id', $row->club_id)->whereNull('admin_id')->update(['admin_id' => $row->user_id]);
        }

        // Event admins had no home before this table and are dropped.
        Schema::dropIfExists('user_roles');
        Schema::dropIfExists('roles');
    }
};
