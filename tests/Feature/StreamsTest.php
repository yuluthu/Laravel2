<?php

namespace Tests\Feature;

use App\Events\GameUpdated;
use App\Models\Event;
use App\Models\Game;
use App\Models\Role;
use App\Models\Team;
use App\Models\User;
use App\Models\UserRole;
use App\Support\Stream;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event as Events;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StreamsTest extends TestCase
{
    use RefreshDatabase;

    private const PITCH_VIDEO = 'https://www.youtube.com/live/pitchVideo1';

    private const GAME_VIDEO = 'https://youtu.be/gameVideo_1';

    private User $admin;

    private Event $event;

    private Game $game;

    protected function setUp(): void
    {
        parent::setUp();

        $this->event = Event::forceCreate(['name' => 'Stream Cup', 'event_type' => 1, 'date_start' => now(), 'date_end' => now(), 'pitches' => 3]);
        $this->admin = User::factory()->create();
        UserRole::create(['user_id' => $this->admin->id, 'role_id' => Role::EVENT_ADMIN, 'club_id' => null, 'event_id' => $this->event->id]);
        $home = Team::forceCreate(['name' => 'Home', 'club_id' => 0]);
        $away = Team::forceCreate(['name' => 'Away', 'club_id' => 0]);
        $this->game = Game::forceCreate(['event_id' => (string) $this->event->id, 'team_a_id' => $home->id, 'team_b_id' => $away->id, 'start_time' => now(), 'pitch' => 2]);
    }

    private function url(string $rest = ''): string
    {
        return "/api/events/{$this->event->id}/games/{$this->game->id}{$rest}";
    }

    private function saveEvent(array $changes)
    {
        return $this->actingAs($this->admin)->patchJson("/api/events/{$this->event->id}", $changes + [
            'name' => 'Stream Cup', 'event_type' => 1, 'date_start' => now()->toDateString(), 'date_end' => now()->toDateString(), 'pitches' => 3, 'timeouts' => 1,
        ]);
    }

    private function saveGameLink(?string $url)
    {
        return $this->actingAs($this->admin)->putJson($this->url('/stream'), ['url' => $url]);
    }

    private function assertPlays(?string $id): void
    {
        $this->getJson($this->url())->assertOk()
            ->assertJsonPath('stream', $id === null ? null : "https://www.youtube-nocookie.com/embed/{$id}");
    }

    #[DataProvider('links')]
    public function test_links_become_player_addresses(string $link, ?string $embed): void
    {
        $this->assertSame($embed, Stream::embed($link, 'scores.test'));
    }

    public static function links(): array
    {
        $youtube = 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ';
        $twitch = 'https://player.twitch.tv/?parent=scores.test&autoplay=false&';

        return [
            'video' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&list=PL1', $youtube],
            'phone' => ['https://m.youtube.com/watch?v=dQw4w9WgXcQ', $youtube],
            'live' => ['https://youtube.com/live/dQw4w9WgXcQ?feature=share', $youtube],
            'shared' => ['https://youtu.be/dQw4w9WgXcQ?si=abc', $youtube],
            'no https' => ['youtu.be/dQw4w9WgXcQ', $youtube],
            'from a second' => ['https://youtu.be/dQw4w9WgXcQ?t=3723', $youtube.'?start=3723'],
            'from a time' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=1h2m3s', $youtube.'?start=3723'],
            'twitch channel' => ['https://www.twitch.tv/Some_Channel', $twitch.'channel=Some_Channel'],
            'twitch video' => ['https://www.twitch.tv/videos/123456', $twitch.'video=123456'],
            'twitch video from a time' => ['https://www.twitch.tv/videos/123456?t=1h2m3s', $twitch.'video=123456&time=1h2m3s'],

            'another site' => ['https://example.com/watch?v=dQw4w9WgXcQ', null],
            'a lookalike' => ['https://youtube.com.example.com/watch?v=dQw4w9WgXcQ', null],
            'hidden behind a sign-in' => ['https://youtube.com@example.com/watch?v=dQw4w9WgXcQ', null],
            'a script' => ['javascript:alert(1)//youtu.be/dQw4w9WgXcQ', null],
            'markup in the id' => ['https://youtu.be/"><script>', null],
            'youtube channel' => ['https://www.youtube.com/@somebody/live', null],
            'youtube list' => ['https://www.youtube.com/watch?v[]=dQw4w9WgXcQ', null],
            'twitch home' => ['https://www.twitch.tv/', null],
            'twitch directory' => ['https://www.twitch.tv/directory', null],
            'nonsense' => ['http://', null],
        ];
    }

    public function test_a_game_uses_its_pitchs_stream_unless_it_has_its_own(): void
    {
        $this->assertPlays(null);

        $this->saveEvent(['streams' => [1 => 'https://youtu.be/otherPitch1', 2 => self::PITCH_VIDEO, 3 => '']])->assertNoContent();
        $this->assertPlays('pitchVideo1');

        $this->saveGameLink(self::GAME_VIDEO)->assertNoContent();
        $this->assertPlays('gameVideo_1');

        $this->saveGameLink('')->assertNoContent();
        $this->assertPlays('pitchVideo1');
    }

    public function test_a_recording_can_be_added_after_the_game(): void
    {
        $this->game->forceFill(['started_at' => now(), 'finished_at' => now()])->save();

        $this->saveGameLink(self::GAME_VIDEO)->assertNoContent();
        $this->assertPlays('gameVideo_1');
    }

    public function test_a_twitch_channel_is_only_shown_until_the_game_finishes(): void
    {
        $this->saveGameLink('https://www.twitch.tv/some_channel')->assertNoContent();
        $this->assertStringContainsString('parent=scores.test&', $this->getJson('http://scores.test'.$this->url())->json('stream'));

        $this->game->forceFill(['finished_at' => now()])->save();
        $this->assertPlays(null);
    }

    public function test_only_the_events_admins_set_and_read_the_links(): void
    {
        $this->saveEvent(['streams' => [2 => self::PITCH_VIDEO]])->assertNoContent();
        $this->getJson($this->url())->assertJsonPath('streamLinks', ['game' => null, 'pitch' => self::PITCH_VIDEO]);
        $this->getJson("/api/events/{$this->event->id}")->assertJsonPath('event.streams.2', self::PITCH_VIDEO);

        // Even the game's timekeeper.
        $timekeeper = User::factory()->create();
        $this->game->forceFill(['timekeeper_id' => $timekeeper->id])->save();
        $this->actingAs($timekeeper)->putJson($this->url('/stream'), ['url' => self::GAME_VIDEO])->assertForbidden();
        $this->getJson($this->url())->assertJsonPath('streamLinks', null)->assertJsonPath('canEdit', true);
        $this->getJson("/api/events/{$this->event->id}")->assertJsonPath('event.streams', null);
        $this->assertNull($this->game->fresh()->stream_url);
    }

    public function test_a_game_of_another_event_is_not_found(): void
    {
        $other = Event::forceCreate(['name' => 'Other Cup', 'event_type' => 1, 'date_start' => now(), 'date_end' => now()]);

        $this->actingAs(User::factory()->withRole()->create())
            ->putJson("/api/events/{$other->id}/games/{$this->game->id}/stream", ['url' => self::GAME_VIDEO])
            ->assertNotFound();
    }

    public function test_other_links_are_refused(): void
    {
        $message = 'Enter a link to a YouTube video or live stream, or to a Twitch channel or video.';

        $this->saveGameLink('https://example.com/video')->assertJsonPath('errors.url.0', $message);
        $this->saveEvent(['streams' => [1 => '', 2 => 'https://www.youtube.com/@somebody']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['streams.2' => $message]);
    }

    public function test_pitch_links_stay_when_not_sent_and_go_with_their_pitch(): void
    {
        $this->saveEvent(['streams' => [2 => self::PITCH_VIDEO, 3 => self::GAME_VIDEO, 9 => self::GAME_VIDEO]])->assertNoContent();
        $this->assertSame([2 => self::PITCH_VIDEO, 3 => self::GAME_VIDEO], $this->event->fresh()->pitch_streams);

        $this->saveEvent(['pitches' => 2])->assertNoContent();
        $this->assertSame([2 => self::PITCH_VIDEO], $this->event->fresh()->pitch_streams);

        $this->saveEvent(['streams' => [1 => '', 2 => '']])->assertNoContent();
        $this->assertNull($this->event->fresh()->pitch_streams);
    }

    public function test_people_watching_are_told_about_a_new_link(): void
    {
        Events::fake([GameUpdated::class]);
        $this->saveGameLink(self::GAME_VIDEO)->assertNoContent();
        Events::assertDispatchedTimes(GameUpdated::class, 1);

        // A pitch's link: only games under way there, and only when it changed.
        $this->game->forceFill(['started_at' => now()])->save();
        $this->saveEvent(['streams' => [1 => self::PITCH_VIDEO]])->assertNoContent();
        Events::assertDispatchedTimes(GameUpdated::class, 1);
        $this->saveEvent(['streams' => [1 => self::PITCH_VIDEO, 2 => self::PITCH_VIDEO]])->assertNoContent();
        Events::assertDispatchedTimes(GameUpdated::class, 2);
        $this->saveEvent(['streams' => [1 => self::PITCH_VIDEO, 2 => self::PITCH_VIDEO]])->assertNoContent();
        Events::assertDispatchedTimes(GameUpdated::class, 2);
    }
}
