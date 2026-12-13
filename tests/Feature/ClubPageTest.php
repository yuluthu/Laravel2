<?php

namespace Tests\Feature;

use App\Models\Club;
use App\Models\ClubUser;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClubPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_club_admin_sees_names_but_no_emails(): void
    {
        $club = Club::forceCreate(['name' => 'Home club', 'club_type' => 1, 'active' => true]);
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $stranger = User::factory()->create();
        ClubUser::create(['club_id' => $club->id, 'user_id' => $admin->id]);
        ClubUser::create(['club_id' => $club->id, 'user_id' => $member->id]);
        UserRole::create(['user_id' => $admin->id, 'role_id' => Role::CLUB_ADMIN, 'club_id' => $club->id]);

        $response = $this->actingAs($admin)->getJson("/api/clubs/{$club->id}")->assertOk();

        $response->assertJsonPath('canEdit', true)
            ->assertJsonFragment(['id' => $member->id, 'name' => $member->name])
            ->assertJsonFragment(['id' => $stranger->id, 'name' => $stranger->name]);

        foreach ([$admin, $member, $stranger] as $user) {
            $this->assertStringNotContainsString($user->email, $response->getContent());
        }
    }
}
