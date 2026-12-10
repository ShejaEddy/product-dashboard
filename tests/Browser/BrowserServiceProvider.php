<?php

namespace Tests\Browser;

use App\Exceptions\ReminderBlocked;
use App\Models\Integration;
use App\Models\Ticket;
use App\Services\Gmail;
use App\Services\Workspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Livewire\Component;
use Livewire\Livewire;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\RawMessage;

class BrowserServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $clockFile = config('browser_testing_root').'/clock.txt';
        $clock = is_file($clockFile) ? trim(file_get_contents($clockFile)) : '2026-11-10 07:00:00 UTC';
        Carbon::setTestNow($clock);
        CarbonImmutable::setTestNow($clock);
        config(['filesystems.disks.tmp-for-tests' => ['driver' => 'local', 'root' => config('browser_testing_root').'/uploads', 'throw' => true], 'filesystems.disks.local.root' => config('browser_testing_root').'/private']);
        Livewire::component('browser-select-fixture', SelectFixture::class);
        $this->loadViewsFrom(__DIR__.'/views', 'browser');
        Route::get('/__browser__/selections', SelectFixture::class)->middleware('web');
        Queue::fake();
        $this->app->bind(Gmail::class, fn () => new class extends Gmail
        {
            protected function reminderMailboxHeaders(string $identifier, CarbonInterface $after, array $references = []): array
            {
                if (Workspace::preference('browser_schedule_mail_failure', false)) {
                    throw new ReminderBlocked('schedule_mail_unavailable');
                }

                return ['account' => 'eddy@example.test', 'messages' => Workspace::preference('browser_schedule_mail', [])];
            }
        });
        Mail::extend('smtp', fn () => new class extends ArrayTransport
        {
            public function start(): void
            {
                if (Workspace::preference('browser_smtp_failure') === 'reject') {
                    throw new TransportException('Synthetic SMTP login refused; private value must not render', 535);
                }
            }

            public function stop(): void {}

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                $this->start();
                if (Workspace::preference('browser_smtp_failure') === 'uncertain') {
                    throw new TransportException('Synthetic connection lost after DATA');
                }
                $sent = parent::send($message, $envelope);
                $outbox = Workspace::preference('browser_smtp_outbox', []);
                $outbox[] = ['subject' => $message->getSubject(), 'message_id' => $sent->getMessageId(), 'html' => $message->getHtmlBody(), 'text' => $message->getTextBody()];
                Workspace::put('browser_smtp_outbox', $outbox);

                return $sent;
            }
        });
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if (in_array($path, ['/api/issues/2-1/attachments/conversation-image', '/api/issues/2-1/attachments/conversation-image-copy', '/api/issues/2-3/attachments/conversation-image'], true)) {
                return Http::response(['id' => basename($path), 'name' => 'order-evidence.png', 'mimeType' => 'image/png', 'url' => '/api/files/order-evidence.png']);
            }
            if ($path === '/api/files/order-evidence.png') {
                $image = imagecreatetruecolor(600, 180);
                imagefill($image, 0, 0, imagecolorallocate($image, 238, 243, 235));
                imagestring($image, 5, 24, 30, 'Order 101 / Invoice evidence', imagecolorallocate($image, 19, 91, 70));
                imagestring($image, 4, 24, 78, 'Completed: yes    Invoice: pending', imagecolorallocate($image, 32, 56, 49));
                imagestring($image, 3, 24, 125, 'Synthetic browser fixture - no customer data', imagecolorallocate($image, 82, 100, 91));
                ob_start();
                imagepng($image);

                return Http::response(ob_get_clean(), 200, ['Content-Type' => 'image/png']);
            }
            if (str_starts_with($request->url(), 'https://bildaudigital.youtrack.cloud/api/')) {
                $remote = Workspace::preference('browser_remote_issues', []);
                if (preg_match('~/issues/([^/]+)/tags(?:/([^/]+))?$~', $path, $tagMatch)) {
                    $ticket = Ticket::where('remote_id', $tagMatch[1])->firstOrFail();
                    $payload = $remote[$ticket->remote_id] ?? $ticket->payload;
                    $tags = collect($payload['tags'] ?? [])->keyBy('id');
                    if ($request->method() === 'DELETE') {
                        $tags->forget(rawurldecode($tagMatch[2]));
                    } elseif ($request->method() === 'POST') {
                        $tag = collect(Integration::findOrFail('youtrack')->settings['tags'])->firstWhere('id', $request['id']);
                        $tags->put($tag['id'], $tag);
                    }
                    $payload['tags'] = $tags->values()->all();
                    $payload['updated'] = now()->getTimestampMs();
                    $remote[$ticket->remote_id] = $payload;
                    Workspace::put('browser_remote_issues', $remote);
                    if (Workspace::preference('browser_refresh_failure') === $ticket->remote_id) {
                        Workspace::put('browser_refresh_pending_failure', $ticket->remote_id);
                        Workspace::put('browser_refresh_failure', null);
                    }

                    return Http::response($request->method() === 'GET' ? $payload['tags'] : []);
                }
                if (preg_match('~/issues/([^/]+)(/comments|/attachments|/activities)?$~', $path, $match)) {
                    $ticket = Ticket::where('identifier', rawurldecode($match[1]))->orWhere('remote_id', $match[1])->first();
                    $payload = $ticket ? ($remote[$ticket->remote_id] ?? $ticket->payload) : collect($remote)->first(fn ($issue) => in_array(rawurldecode($match[1]), [$issue['id'], $issue['idReadable']], true));
                    if (! $payload) {
                        return Http::response(['error_description' => 'Synthetic ticket unavailable'], 404);
                    }
                    if ($request->method() === 'GET' && ! isset($match[2]) && Workspace::preference('browser_refresh_pending_failure') === $payload['id']) {
                        Workspace::put('browser_refresh_pending_failure', null);

                        return Http::response([], 503);
                    }
                    if (($match[2] ?? '') === '/comments') {
                        if ($request->method() === 'GET') {
                            return Http::response(array_slice($payload['comments'] ?? [], (int) ($request['$skip'] ?? 0), (int) ($request['$top'] ?? 100)));
                        }
                        $comment = ['id' => 'browser-comment', 'visibility' => $request['visibility'] ?? ['$type' => 'LimitedVisibility', 'permittedGroups' => [['id' => 'team', 'name' => 'Requests Team']]], 'text' => $request['text'], 'created' => now()->getTimestampMs(), 'author' => ['id' => 'owner', 'fullName' => 'Eddy Test']];
                        $payload['comments'][] = $comment;
                        $remote[$payload['id']] = $payload;
                        Workspace::put('browser_remote_issues', $remote);

                        return Http::response($comment);
                    }
                    if (($match[2] ?? '') === '/attachments') {
                        return Http::response(array_slice($payload['attachments'] ?? [], (int) ($request['$skip'] ?? 0), (int) ($request['$top'] ?? 100)));
                    }
                    if (isset($match[2])) {
                        return Http::response([]);
                    }

                    if ($request->method() === 'POST') {
                        foreach ($request['customFields'] ?? [] as $field) {
                            foreach ($payload['customFields'] as &$current) {
                                if ($current['id'] === $field['id']) {
                                    $current = array_merge($current, $field);
                                    if (isset($field['value']['id']) && ! isset($field['value']['name'])) {
                                        $discovered = collect(Integration::find('youtrack')?->settings['fields'] ?? [])->firstWhere('field.name', $current['name']);
                                        $value = collect($discovered['bundle']['values'] ?? [])->firstWhere('id', $field['value']['id']);
                                        $current['value'] = array_merge($field['value'], $value ?? []);
                                    }
                                    if ($current['name'] === 'Status') {
                                        $payload['resolved'] = ($current['value']['isResolved'] ?? false) ? now()->getTimestampMs() : null;
                                    }
                                }
                            }
                            unset($current);
                        }
                        if (isset($request['description'])) {
                            $payload['description'] = $request['description'];
                        }
                        $payload['updated'] = now()->getTimestampMs();
                        $remote[$payload['id']] = $payload;
                        Workspace::put('browser_remote_issues', $remote);
                        if (isset($request['customFields']) && Workspace::preference('browser_status_ack_lost') === $payload['id']) {
                            Workspace::put('browser_status_ack_lost', null);
                            throw new ConnectionException('Synthetic status acknowledgement lost');
                        }
                    }
                    if ($payload['idReadable'] === 'REQ-E2E-STALE-LABEL') {
                        $payload['resolved'] = now()->getTimestampMs();
                        $payload['customFields'][0]['value'] = ['id' => 'Done', 'name' => 'Done'];
                    }
                    if ($payload['idReadable'] === 'REQ-E2E-CONFLICT') {
                        $payload['summary'] = 'Changed by another person';
                    }

                    return Http::response($payload);
                }
                if (str_ends_with($path, '/issues')) {
                    if (str_contains($request['query'] ?? '', 'invalid:')) {
                        return Http::response(['error_description' => 'Unknown search attribute: invalid'], 400);
                    }
                    $tickets = Ticket::orderBy('id')->skip((int) ($request['$skip'] ?? 0))->take((int) ($request['$top'] ?? 100))->get();

                    return Http::response($tickets->map(fn ($ticket) => $remote[$ticket->remote_id] ?? $ticket->payload)->all());
                }

                return Http::response([]);
            }
            if ($request->url() === 'https://api.openai.com/v1/responses') {
                return Http::response(['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"ok":true}']]]]]);
            }
            if (str_starts_with($request->url(), 'https://api.openai.com/v1/models')) {
                return Http::response(['data' => [['id' => 'gpt-5-mini'], ['id' => 'gpt-5']]]);
            }
            throw new \RuntimeException('Unexpected external request in isolated browser test.');
        });
    }
}

class SelectFixture extends Component
{
    public bool $locked = true;

    public string $choice = 'review';

    public array $choices = ['review', 'pending'];

    public function mount(): void
    {
        $saved = Workspace::preference('browser_select_values', []);
        $this->choice = $saved['choice'] ?? $this->choice;
        $this->choices = $saved['choices'] ?? $this->choices;
    }

    public function save(): void
    {
        Workspace::put('browser_select_values', ['choice' => $this->choice, 'choices' => $this->choices]);
    }

    public function render()
    {
        return view('browser::selections')->layout('layouts.desk');
    }
}
