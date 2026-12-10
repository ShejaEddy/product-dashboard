<?php

namespace App\Http\Controllers;

use App\Models\Integration;
use App\Services\Gmail;
use App\Services\Workspace;
use Google\Service\Gmail as GoogleGmail;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

class GmailConnectionController extends Controller
{
    public function connect(Request $request, Gmail $gmail)
    {
        try {
            $client = $gmail->client();
            $scopes = [GoogleGmail::GMAIL_READONLY];
            if ($request->boolean('send')) {
                $scopes[] = GoogleGmail::GMAIL_SEND;
            }
            $state = Str::random(64);
            $request->session()->put('gmail_oauth', ['state' => $state, 'expires' => now()->addMinutes(10)->timestamp, 'send' => $request->boolean('send')]);
            $client->setScopes($scopes);
            $client->setState($state);

            return redirect()->away($client->createAuthUrl());
        } catch (Throwable) {
            return redirect()->route('desk', 'settings')->with('integration_error', 'Save Google OAuth client credentials before connecting Gmail. Nothing was sent.');
        }
    }

    public function callback(Request $request, Gmail $gmail)
    {
        $pending = $request->session()->pull('gmail_oauth');
        if (! $pending || $pending['expires'] < now()->timestamp || ! hash_equals($pending['state'], (string) $request->query('state'))) {
            return redirect()->route('desk', 'settings')->with('integration_error', 'Gmail connection expired or state did not match. Start the connection again.');
        }
        if ($request->query('error') || ! $request->filled('code')) {
            return redirect()->route('desk', 'settings')->with('integration_error', 'Gmail access was not granted. Cached messages and manual reminders are retained.');
        }
        try {
            $client = $gmail->client();
            $token = $client->fetchAccessTokenWithAuthCode($request->query('code'));
            if (isset($token['error']) || empty($token['access_token'])) {
                throw new \RuntimeException('Authorization not granted.');
            }
            $client->setAccessToken($token);
            $email = (new GoogleGmail($client))->users->getProfile('me')->getEmailAddress();
            $integration = Integration::findOrFail('gmail');
            $settings = $integration->settings ?? [];
            if (! empty($settings['email']) && strcasecmp($settings['email'], $email) !== 0) {
                throw new \RuntimeException('Selected account changed.');
            }
            $secrets = $integration->secrets;
            $token['refresh_token'] ??= $secrets['token']['refresh_token'] ?? null;
            $secrets['token'] = $token;
            $settings['email'] = $email;
            $settings['scopes'] = preg_split('/\s+/', trim($token['scope'] ?? ''), flags: PREG_SPLIT_NO_EMPTY);
            $settings['send_enabled'] = ($pending['send'] ?? false) && in_array(GoogleGmail::GMAIL_SEND, $settings['scopes'], true);
            $integration->update(['secrets' => $secrets, 'settings' => $settings, 'status' => 'connected', 'error' => null]);
            Workspace::record('Connected', 'Gmail', 'Mailbox authorized. No email sent.');

            return redirect()->route('desk', 'settings');
        } catch (Throwable) {
            return redirect()->route('desk', 'settings')->with('integration_error', 'Gmail could not be connected. Check the OAuth client, redirect URI and selected account. Cached evidence was retained.');
        }
    }
}
