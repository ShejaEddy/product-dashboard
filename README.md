# Bildau Product Desk

Local product management for YouTrack REQ, manual email reminders and optional Gmail intake. PHP 8.4, Laravel 13, Livewire, free Flux components, Tailwind and SQLite. All PHP, Composer and Node commands run in Docker through Sail after bootstrap.

## Setup

Docker Desktop must be running. Bootstrap PHP dependencies with the official Sail Composer container:

```sh
docker run --rm -v "$PWD:/app" -w /app laravelsail/php84-composer:latest composer install --no-interaction
cp .env.example .env
vendor/bin/sail up -d
vendor/bin/sail artisan key:generate
vendor/bin/sail artisan migrate
vendor/bin/sail npm ci
vendor/bin/sail npm run build
vendor/bin/sail artisan dashboard:owner
```

Open http://127.0.0.1:8096. Public registration is disabled. In the installed workspace, initial owner login details are in the ignored private file `storage/app/private/owner-login.txt`; replace the password with the owner recovery command when ready. The owner command asks for a password without echoing it. It refuses to create a second owner. Keep `.env` private; never regenerate an established `APP_KEY`.

## Start / stop / update

```sh
./bin/start
./bin/stop
vendor/bin/sail composer install
vendor/bin/sail npm ci
vendor/bin/sail npm run build
vendor/bin/sail artisan migrate
vendor/bin/sail artisan queue:restart
vendor/bin/sail artisan test
```

Start runs the web app, one queue worker and scheduler in the Sail container. Stop preserves SQLite and encrypted credentials. Docker and the Mac must stay awake for timely reminders. The dashboard shows heartbeat age and source freshness; after restart it refreshes sources before evaluating currently due reminders.

For optional Gmail SMTP sending, copy `config/smtp.example.json` to `storage/app/private/smtp.json` and restrict its permissions to `600`. Enter your Google app password in `app_password`; the installed checkout already has the private blank file. In Settings → Connect or manage Gmail, use Check SMTP login; this sends no email. Reminder sending reads the file on each request. Keep the private file out of Git and do not use your normal Google password. SMTP does not provide inbox access. For optional scheduled follow-ups, configure the read-only IMAP flags from the same safe template or connect Gmail read access; verify it with Check read-only mailbox in Settings. No schedule is enabled by setup.

Configure integrations in Settings. See [operations](docs/operations.md) for Gmail setup and manual reminders, backups, key recovery and rollback. See [verification](docs/verification.md) for phase checks and current verification limits.
