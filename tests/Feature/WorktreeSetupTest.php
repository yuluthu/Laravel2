<?php

namespace Tests\Feature;

use Dotenv\Dotenv;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class WorktreeSetupTest extends TestCase
{
    private const ENV = "APP_URL=http://localhost:8000\nDB_DATABASE=laravel\nDB_PASSWORD='a\$1b'\nREVERB_PORT=8081\nREVERB_SERVER_PORT=8081\nVITE_REVERB_PORT=\"\${REVERB_PORT}\"\n";

    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->folder = sys_get_temp_dir().'/worktrees-'.uniqid();
        $this->copyIn('Fix-Goals');
        $this->app->setBasePath("{$this->folder}/Fix-Goals");
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);

        parent::tearDown();
    }

    private function copyIn(string $name, string $env = self::ENV): void
    {
        File::ensureDirectoryExists("{$this->folder}/{$name}");
        // A worktree's .git is a file that points at the main folder's.
        File::put("{$this->folder}/{$name}/.git", 'gitdir: elsewhere');
        File::put("{$this->folder}/{$name}/.env", $env);
    }

    private function env(): array
    {
        return Dotenv::parse(File::get("{$this->folder}/Fix-Goals/.env"));
    }

    public function test_a_worktree_gets_its_own_database_and_ports(): void
    {
        Process::fake();
        $this->artisan('worktree:setup')->assertSuccessful();

        $env = $this->env();
        $this->assertSame('laravel_fix_goals', $env['DB_DATABASE']);
        $this->assertSame("http://fix-goals.localhost:{$env['SERVER_PORT']}", $env['APP_URL']);
        $this->assertNotContains($env['SERVER_PORT'], ['8000', $env['REVERB_PORT']]);
        $this->assertNotSame('8081', $env['REVERB_PORT']);
        $this->assertSame($env['REVERB_PORT'], $env['REVERB_SERVER_PORT']);
        $this->assertSame($env['REVERB_PORT'], $env['VITE_REVERB_PORT']);
        $this->assertSame('a$1b', $env['DB_PASSWORD']);
        // The database this fills must be the new one, never the shared one.
        Process::assertRan(fn (PendingProcess $process) => in_array('migrate', $process->command, true)
            && $process->environment['DB_DATABASE'] === 'laravel_fix_goals');
        // The live update port is built into the pages.
        Process::assertRan(fn (PendingProcess $process) => in_array('build', $process->command, true)
            && $process->environment['VITE_REVERB_PORT'] === $env['REVERB_PORT']);
    }

    public function test_two_worktrees_get_different_ports(): void
    {
        Process::fake();
        $this->artisan('worktree:setup')->assertSuccessful();
        $first = $this->env();
        $this->copyIn('Other', File::get("{$this->folder}/Fix-Goals/.env"));
        $this->copyIn('Fix-Goals');

        $this->artisan('worktree:setup')->assertSuccessful();

        $this->assertNotSame($first['SERVER_PORT'], $this->env()['SERVER_PORT']);
        $this->assertNotSame($first['REVERB_PORT'], $this->env()['REVERB_PORT']);
    }

    public function test_running_it_again_changes_nothing(): void
    {
        Process::fake();
        $this->artisan('worktree:setup')->assertSuccessful();
        $before = $this->env();
        Process::assertRanTimes(fn () => true, 3);

        $this->artisan('worktree:setup')->assertSuccessful();

        $this->assertSame($before, $this->env());
        Process::assertRanTimes(fn () => true, 3);
    }

    public function test_a_failure_leaves_the_env_file_to_try_again(): void
    {
        Process::fake(['*migrate*' => Process::result(errorOutput: 'No database server', exitCode: 1), '*' => '']);

        $this->artisan('worktree:setup')->expectsOutputToContain('No database server')->assertFailed();

        $this->assertSame(self::ENV, File::get("{$this->folder}/Fix-Goals/.env"));
    }

    public function test_the_main_folder_is_refused(): void
    {
        Process::fake();
        File::delete("{$this->folder}/Fix-Goals/.git");
        File::makeDirectory("{$this->folder}/Fix-Goals/.git");

        $this->artisan('worktree:setup')->assertFailed();

        $this->assertSame(self::ENV, File::get("{$this->folder}/Fix-Goals/.env"));
        Process::assertNothingRan();
    }
}
