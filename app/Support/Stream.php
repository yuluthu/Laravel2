<?php

namespace App\Support;

use Closure;

/** YouTube and Twitch links that a game can be watched from. */
class Stream
{
    /** @return array<int, mixed> */
    public static function rules(): array
    {
        return ['nullable', 'string', 'max:500', function (string $attribute, mixed $value, Closure $fail) {
            if (is_string($value) && self::parse($value) === null) {
                $fail('Enter a link to a YouTube video or live stream, or to a Twitch channel or video.');
            }
        }];
    }

    /**
     * The address of the player for a link, built only from the id in it.
     *
     * @param  string  $host  the site showing the player, which Twitch insists on knowing
     * @param  bool  $finished  a Twitch channel would then show whatever is on now, not the game
     */
    public static function embed(?string $url, string $host, bool $finished = false): ?string
    {
        [$kind, $id, $start] = ($url === null ? null : self::parse($url)) ?? [null, null, 0];
        $twitch = "https://player.twitch.tv/?parent={$host}&autoplay=false&";

        return match ($kind) {
            'youtube' => "https://www.youtube-nocookie.com/embed/{$id}".($start > 0 ? "?start={$start}" : ''),
            'twitch-video' => "{$twitch}video={$id}".($start > 0 ? sprintf('&time=%dh%dm%ds', intdiv($start, 3600), intdiv($start, 60) % 60, $start % 60) : ''),
            'twitch-channel' => $finished ? null : "{$twitch}channel={$id}",
            null => null,
        };
    }

    /** @return array{string, string, int}|null its kind, id and start in seconds */
    private static function parse(string $url): ?array
    {
        $parts = parse_url(preg_match('~^https?://~i', $url) ? $url : "https://{$url}") ?: [];
        $host = preg_replace('/^(www|m)\./', '', strtolower($parts['host'] ?? ''));
        $path = trim($parts['path'] ?? '', '/');
        parse_str($parts['query'] ?? '', $query);
        $start = self::seconds($query['t'] ?? $query['start'] ?? null);

        if ($host === 'youtube.com' || $host === 'youtu.be') {
            $id = match (true) {
                $host === 'youtu.be' => $path,
                $path === 'watch' => $query['v'] ?? null,
                default => preg_replace('~^(live|shorts)/~', '', $path),
            };

            return is_string($id) && preg_match('/^[\w-]{11}$/D', $id) ? ['youtube', $id, $start] : null;
        }

        if ($host === 'twitch.tv') {
            if (preg_match('~^videos/(\d+)$~D', $path, $match)) {
                return ['twitch-video', $match[1], $start];
            }

            if (preg_match('/^\w{3,25}$/D', $path) && ! in_array($path, ['directory', 'videos'], true)) {
                return ['twitch-channel', $path, 0];
            }
        }

        return null;
    }

    /** Seconds from 90, 90s or 1h2m3s. */
    private static function seconds(mixed $time): int
    {
        return is_string($time) && preg_match('/^(?:(\d{1,3})h)?(?:(\d{1,4})m)?(?:(\d{1,6})s?)?$/D', $time, $match)
            ? (int) ($match[1] ?? 0) * 3600 + (int) ($match[2] ?? 0) * 60 + (int) ($match[3] ?? 0)
            : 0;
    }
}
