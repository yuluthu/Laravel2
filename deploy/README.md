# Deploying to a Linux server

Every push to `main` (production) or `dev` (development) runs the tests and lint, then [the deploy workflow](../.github/workflows/deploy.yml)
builds the app on GitHub, uploads it over SSH to `releases/<commit>` and runs
[activate.sh](activate.sh). That script links the shared `.env` and `storage`, runs migrations,
caches config and routes, then points the `current` symlink at the new release. If a migration
fails, the old release stays live.

The server only needs PHP; Composer and Node run on GitHub.

## One-time server setup

Commands assume Ubuntu or Debian, a user called `deploy` and the app in `/srv/laravel2`.

1. **Packages:** Apache 2.4.47 or newer (Ubuntu 22.04+ and Debian 12+ have it), MariaDB, and
   PHP 8.4 with FPM and these extensions: `bcmath curl intl mbstring mysql pcntl xml zip`.
   Use PHP-FPM, not `libapache2-mod-php`; if mod_php is installed, run
   `a2dismod php8.4 mpm_prefork && a2enmod mpm_event`.

2. **Deploy user:** create `deploy` and add the public half of a new SSH key pair to
   `/home/deploy/.ssh/authorized_keys`. The private half goes to GitHub (step 8).

3. **Folders:** `mkdir -p /srv/laravel2/shared && chown -R deploy:deploy /srv/laravel2`

4. **Database:** create a database and a user for it in MariaDB:
   ```sql
   CREATE DATABASE quadtrack;
   CREATE USER 'quadtracklaravel'@'localhost' IDENTIFIED BY 'password';
   GRANT ALL ON quadtrack.* TO 'quadtracklaravel'@'localhost';
   ```

5. **Settings:** copy `.env.example` to `/srv/laravel2/shared/.env` and change at least:
   - `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://your-domain`
   - `APP_KEY`: generate one with `php -r "echo 'base64:'.base64_encode(random_bytes(32)).PHP_EOL;"`
   - `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` from step 4 (`DB_HOST=127.0.0.1` is right)
   - `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`: any random strings
   - `REVERB_HOST=127.0.0.1`, `REVERB_PORT=8080`, `REVERB_SCHEME=http`: the app sends
     updates straight to Reverb on the server. Browsers use the `VITE_REVERB_*` values
     from step 8 instead.
   - `BROADCAST_CONNECTION=reverb`
   - `LOG_LEVEL=warning`

6. **PHP-FPM:** in `/etc/php/8.4/fpm/pool.d/www.conf` set `user = deploy` and `group = deploy`,
   so PHP can write to the shared storage folder. Then `systemctl restart php8.4-fpm`.

   Each deploy reloads PHP-FPM so it picks up the new release straight away. Let `deploy` do
   that without a password: run `visudo -f /etc/sudoers.d/deploy` and add
   ```
   deploy ALL=(root) NOPASSWD: /usr/bin/systemctl reload php8.4-fpm
   ```

7. **Apache:**
   ```sh
   a2enmod proxy proxy_http proxy_fcgi setenvif rewrite
   # Copy deploy/apache.conf from this repo to /etc/apache2/sites-available/laravel2.conf
   # and change the domain in it, then:
   a2ensite laravel2 && a2dissite 000-default
   systemctl reload apache2
   certbot --apache -d your-domain --redirect --hsts
   ```
   [apache.conf](apache.conf) sends PHP to PHP-FPM and websockets on `/app/` to Reverb.

8. **GitHub:** under Settings > Secrets and variables > Actions, add:

   | Kind | Name | Value |
   |---|---|---|
   | Secret | `DEPLOY_SSH_KEY` | the private key from step 2 |
   | Secret | `DEPLOY_KNOWN_HOSTS` | output of `ssh-keyscan your-server`, run from a machine you trust |
   | Variable | `DEPLOY_HOST` | the server's hostname or IP |
   | Variable | `DEPLOY_USER` | `deploy` |
   | Variable | `DEPLOY_PATH` | `/srv/laravel2` |
   | Variable | `DEPLOY_PORT` | only if SSH isn't on port 22 |
   | Variable | `VITE_APP_NAME` | the app's name |
   | Variable | `VITE_REVERB_APP_KEY` | same as `REVERB_APP_KEY` |
   | Variable | `VITE_REVERB_HOST` | your domain |

9. **First deploy:** push to `main` and wait for the workflow to finish.

10. **Reverb:** after the first deploy, copy [reverb.service](reverb.service) to
    `/etc/systemd/system/`, then `systemctl enable --now reverb`.

## Development site

Pushes to `dev` deploy the same way, with the settings of the `development` GitHub environment.
Set it up like production, with its own folder, database, domain and Reverb port so it can't
touch the live site. These steps assume `/srv/laravel2-dev` and port 8082 on the same server:

1. Folders, database and settings: repeat steps 3 to 5 with `/srv/laravel2-dev`, a new
   database, and in `shared/.env` the dev `APP_URL` and `REVERB_PORT=8082`.
2. Apache: a second site from [apache.conf](apache.conf) with the dev domain, `/srv/laravel2-dev`
   paths, port 8082 in `ProxyPass` and its own log names. Run `certbot --apache -d <dev domain> --redirect --hsts`.
3. GitHub: under Settings > Environments, create `development` and add these variables. Anything
   left out falls back to the repository's production values.

   | Name | Value |
   |---|---|
   | `DEPLOY_ENVIRONMENT` | `development`; the workflow refuses to deploy `dev` without it |
   | `DEPLOY_PATH` | `/srv/laravel2-dev` |
   | `VITE_APP_NAME` | e.g. the app's name with "(dev)" |
   | `VITE_REVERB_APP_KEY` | the dev `REVERB_APP_KEY` |
   | `VITE_REVERB_HOST` | the dev domain |

   Add `DEPLOY_HOST`, `DEPLOY_USER` and the SSH secrets too if dev is on another server.
4. Push to `dev`, then add a `reverb-dev.service` copied from [reverb.service](reverb.service)
   with the `/srv/laravel2-dev` paths and `--port=8082`, and `systemctl enable --now reverb-dev`.

## Day to day

- **Changing `shared/.env`:** each deploy caches the settings, so an edit only takes effect after
  `cd /srv/laravel2/current && php artisan optimize && sudo systemctl reload php8.4-fpm`
  (or the next deploy).

- **HTTPS only:** a server set up before `--hsts` was added to step 7 gets it with
  `certbot enhance --cert-name your-domain --redirect --hsts`. Session cookies are marked secure
  whenever `APP_URL` starts with `https://`.

- **Logs:** `/srv/laravel2/shared/storage/logs/laravel.log`, and `journalctl -u reverb` for Reverb.
- **Roll back:** as `deploy`, run
  ```sh
  ln -sfn /srv/laravel2/releases/<older-commit> /srv/laravel2/current
  sudo systemctl reload php8.4-fpm
  php /srv/laravel2/current/artisan reverb:restart
  ```
  This doesn't undo migrations.
- **Logs (Apache):** `/var/log/apache2/laravel2-error.log`.
- **Backups:** nothing backs up the database or `shared/storage` (uploaded logos) for you.
