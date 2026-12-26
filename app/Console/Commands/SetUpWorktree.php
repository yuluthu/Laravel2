<?php

namespace App\Console\Commands;

use Dotenv\Dotenv;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

class SetUpWorktree extends Command
{
    protected $signature = 'worktree:setup';

    protected $description = 'Give this git worktree its own database, with demo data, and its own ports';

    public function handle(): int
    {
        $file = base_path('.env');

        // Only a worktree's .git is a file, so the main folder and a server are never changed.
        if (! is_file(base_path('.git')) || ! is_file($file)) {
            $this->components->error('This is only for a git worktree that has a .env file.');

            return self::FAILURE;
        }

        $current = Dotenv::parse(File::get($file));

        // Only this command sets it.
        if (isset($current['SERVER_PORT'])) {
            $this->components->info("Already set up: {$current['APP_URL']}, database {$current['DB_DATABASE']}.");

            return self::SUCCESS;
        }

        $name = Str::slug(basename(base_path()));
        [$port, $reverbPort] = $this->freePorts();
        // Its own host name, or the browser would share cookies with the other copies on this computer.
        $host = "{$name}.localhost:{$port}";
        $values = [
            'APP_URL' => "http://{$host}",
            // MariaDB allows 64 characters.
            'DB_DATABASE' => substr("{$current['DB_DATABASE']}_".str_replace('-', '_', $name), 0, 64),
            'REVERB_PORT' => (string) $reverbPort,
            'REVERB_SERVER_PORT' => (string) $reverbPort,
            'SANCTUM_STATEFUL_DOMAINS' => "{$host},localhost:{$port},127.0.0.1:{$port}",
            'SERVER_PORT' => (string) $port,
        ];

        // The database comes last, and .env after it, so a failed run can simply be tried again.
        $commands = [
            [PHP_BINARY, 'artisan', 'storage:link'],
            // Some tests need the built pages. It generates the Wayfinder helpers too.
            ['npm', 'run', 'build'],
            [PHP_BINARY, 'artisan', 'migrate', '--seed', '--force'],
        ];

        foreach ($commands as $command) {
            $result = Process::path(base_path())
                // This process has already read the old port from .env, and would hand it down to the build.
                ->env($values + ['VITE_REVERB_PORT' => (string) $reverbPort])
                ->forever()
                ->run($command);

            if ($result->failed()) {
                $this->components->error("{$command[2]} failed: ".trim($result->output()."\n".$result->errorOutput()));

                return self::FAILURE;
            }
        }

        File::put($file, $this->withValues(File::get($file), $values));
        $this->components->info("Ready: {$values['APP_URL']}, database {$values['DB_DATABASE']}.");

        return self::SUCCESS;
    }

    /**
     * Ports no other worktree has been given and nothing is using now.
     *
     * @return array{int, int}
     */
    private function freePorts(): array
    {
        $given = array_map(
            fn (string $env) => (int) (Dotenv::parse(File::get($env))['SERVER_PORT'] ?? 0),
            // Worktrees are made side by side.
            glob(dirname(base_path()).'/*/.env'),
        );
        $busy = function (int $port): bool {
            $socket = @fsockopen('127.0.0.1', $port, timeout: 0.2);

            return $socket !== false && fclose($socket);
        };

        for ($port = 8001; in_array($port, $given, true) || $busy($port) || $busy($port + 1000); $port++);

        return [$port, $port + 1000];
    }

    /**
     * Changed where they are, as later lines can refer to them; new ones go at the end.
     *
     * @param  array<string, string>  $values
     */
    private function withValues(string $env, array $values): string
    {
        foreach ($values as $key => $value) {
            $env = preg_replace("/^{$key}=.*$/m", "{$key}={$value}", $env, count: $found);

            if ($found === 0) {
                $env = rtrim($env)."\n{$key}={$value}\n";
            }
        }

        return $env;
    }
}
