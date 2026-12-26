# QuadTrack

Live scoring for quadball tournaments: clubs, teams, events with rosters, games with a running
clock, and officials. People score on their phones, with or without a signal, while others watch.

Laravel 13 (PHP 8.4), React 19 with Inertia, and Laravel Reverb for live updates.

## Run it

```sh
composer setup   # first time only
composer dev     # server, queue, logs, Vite and Reverb
```

`composer ci:check` runs everything GitHub checks. Pull requests go to `dev`.

## More

- [CLAUDE.md](CLAUDE.md): all the commands, and how the code fits together
- [deploy/README.md](deploy/README.md): setting up a server and deploying
- [docs/superpowers/specs](docs/superpowers/specs): why offline scoring works as it does
