<?php

use App\Jobs\SyncWorkspace;
use App\Models\Integration;
use App\Models\User;
use App\Services\Workspace;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('dashboard:agent-pair {--host-path=}', function () {
    $path = storage_path('app/private/local-agent-token');
    if (! is_file($path)) {
        file_put_contents($path, bin2hex(random_bytes(32)));
        chmod($path, 0600);
    }
    Workspace::put('local_agent_token_hash', hash('sha256', trim(file_get_contents($path))));
    if ($this->option('host-path')) {
        Workspace::put('dashboard_host_path', rtrim($this->option('host-path'), '/'));
    }
    $this->info('Local companion paired privately. No credentials were displayed.');
});

Artisan::command('dashboard:owner {--reset-password}', function () {
    $owner = User::first();
    if ($owner && ! $this->option('reset-password')) {
        $this->error('An owner already exists. Use --reset-password to recover access.');

        return 1;
    }
    $name = $owner?->name ?? $this->ask('Owner name');
    $email = $owner?->email ?? strtolower($this->ask('Owner email'));
    if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $this->error('Enter a valid email address.');

        return 1;
    }
    $password = $this->secret('Password (at least 12 characters)');
    if (strlen($password ?? '') < 12) {
        $this->error('The password must contain at least 12 characters.');

        return 1;
    }
    User::updateOrCreate(['id' => $owner?->id ?? 1], ['name' => $name, 'email' => $email, 'password' => $password]);
    $this->info('Owner account ready. Log in at '.config('app.url'));
})->purpose('Create the single owner or recover their password interactively');

Artisan::command('dashboard:import-youtrack-mcp', function () {
    $input = json_decode(stream_get_contents(STDIN), true);
    if (! is_array($input) || empty($input['token']) || ($input['url'] ?? '') !== 'https://bildaudigital.youtrack.cloud/mcp') {
        $this->error('Expected the existing YouTrack MCP URL and bearer token as JSON on stdin.');

        return 1;
    }
    Integration::updateOrCreate(['name' => 'youtrack'], ['secrets' => ['token' => $input['token']], 'status' => 'configured', 'error' => null]);
    Workspace::record('Connection imported', 'YouTrack MCP', 'Stored encrypted; no credential displayed');
    $this->info('Existing YouTrack MCP connection stored encrypted.');
})->purpose('Import the existing YouTrack MCP bearer connection through stdin');

Artisan::command('dashboard:tick', function () {
    Workspace::put('scheduler_heartbeat', now()->toIso8601String());
    SyncWorkspace::dispatch();
    $this->info('Refresh and eligible follow-up evaluation queued.');
});

Artisan::command('dashboard:backup {name?}', function () {
    $directory = storage_path('app/private/backups');
    if (! is_dir($directory)) {
        mkdir($directory, 0700, true);
    }
    $name = $this->argument('name') ?? now()->format('Ymd-His');
    if (! preg_match('/\A[a-zA-Z0-9_-]+\z/', $name)) {
        $this->error('Use letters, numbers, hyphens and underscores for the backup name.');

        return 1;
    }
    $path = $directory.'/'.$name.'.sqlite';
    if (file_exists($path)) {
        $this->error('That backup already exists. Choose a new name.');

        return 1;
    }
    DB::connection()->getPdo()->exec('VACUUM INTO '.DB::connection()->getPdo()->quote($path));
    chmod($path, 0600);
    $this->info('Consistent SQLite snapshot created at '.$path.'. Preserve APP_KEY separately.');
});

Schedule::command('dashboard:tick')->everyMinute()->withoutOverlapping();
