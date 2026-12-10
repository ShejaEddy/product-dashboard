<?php

namespace App\Services;

use App\Exceptions\ReminderBlocked;
use App\Models\Integration;
use App\Models\MailMessage;
use App\Models\Ticket;
use Carbon\CarbonInterface;
use Google\Client;
use Google\Service\Gmail as GoogleGmail;
use Google\Service\Gmail\Message;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Throwable;

class Gmail
{
    public function checkReminderReadConnection(): void
    {
        $this->reminderMailboxHeaders('REQ-CONNECTION-CHECK', now()->subDay());
    }

    public function checkReminderMailbox(Ticket $ticket, string $recipient, CarbonInterface $activity, int $interval): void
    {
        $references = DB::table('mail_messages')->where('ticket_id', $ticket->id)->whereNotNull('message_id')->select('message_id')
            ->union(DB::table('deliveries')->join('reminder_rules', 'reminder_rules.id', '=', 'deliveries.reminder_rule_id')->where('reminder_rules.ticket_id', $ticket->id)->whereNotNull('deliveries.message_id')->select('deliveries.message_id'))->limit(101)->pluck('message_id')->all();
        if (count($references) > 100) {
            throw new ReminderBlocked('schedule_mail_unavailable');
        }
        $headers = $this->reminderMailboxHeaders($ticket->identifier, $activity->min(now()->subDays($interval)), $references);
        $headers['messages'] = [...$headers['messages'], ...MailMessage::where('ticket_id', $ticket->id)->where('received_at', '>=', $activity)->get(['sender', 'received_at'])->map(fn ($message) => ['from' => $message->sender, 'at' => $message->received_at->timestamp])->all()];
        foreach ($headers['messages'] as $message) {
            try {
                $sender = Address::create($message['from'])->getAddress();
            } catch (\InvalidArgumentException) {
                throw new ReminderBlocked('schedule_mail_unavailable');
            }
            if (empty($message['at'])) {
                throw new ReminderBlocked('schedule_mail_unavailable');
            }
            $at = Carbon::createFromTimestamp($message['at']);
            if (strcasecmp($sender, $recipient) === 0 && $at->gte($activity)) {
                throw new ReminderBlocked('recipient_email_replied', ['time' => $at->timezone('Africa/Kigali')->translatedFormat('d M Y, H:i').' Kigali']);
            }
            if (strcasecmp($sender, $headers['account']) === 0 && $at->gt(now()->subDays($interval))) {
                throw new ReminderBlocked('schedule_mail_sent');
            }
        }
    }

    /** @return array{account: string, messages: array<int, array{from: string, at: int}>} */
    protected function reminderMailboxHeaders(string $identifier, CarbonInterface $after, array $references = []): array
    {
        $settings = json_decode(Storage::disk('local')->get('smtp.json') ?? '{}', true);
        $smtp = $this->smtpSettings();
        if (($settings['imap_read_enabled'] ?? false) === true && $smtp['password'] && filter_var($smtp['username'], FILTER_VALIDATE_EMAIL) && function_exists('imap_open')) {
            $folder = $settings['imap_mailbox'] ?? '[Gmail]/All Mail';
            if (! is_string($folder) || ! preg_match('/\A[^{}\r\n]{1,200}\z/u', $folder)) {
                throw new ReminderBlocked('schedule_mail_unavailable');
            }
            $timeouts = [];
            foreach ([IMAP_OPENTIMEOUT, IMAP_READTIMEOUT, IMAP_WRITETIMEOUT] as $type) {
                $timeouts[$type] = imap_timeout($type);
                imap_timeout($type, 20);
            }
            $mailbox = false;
            try {
                $mailbox = @imap_open('{imap.gmail.com:993/imap/ssl}'.imap_utf7_encode($folder), $smtp['username'], $smtp['password'], OP_READONLY, 1);
                if (! $mailbox) {
                    throw new ReminderBlocked('schedule_mail_unavailable');
                }
                imap_errors();
                $criteria = 'TEXT "'.addcslashes($identifier, '\\"').'"';
                foreach ($references as $reference) {
                    if (! is_string($reference) || preg_match('/[\r\n]/', $reference) || strlen($reference) > 998) {
                        throw new ReminderBlocked('schedule_mail_unavailable');
                    }
                    $quoted = '"'.addcslashes($reference, '\\"').'"';
                    $criteria = 'OR ('.$criteria.') (OR HEADER References '.$quoted.' HEADER In-Reply-To '.$quoted.')';
                }
                $matches = @imap_search($mailbox, 'SINCE "'.$after->copy()->utc()->subDay()->format('d-M-Y').'" ('.$criteria.')', SE_UID) ?: [];
                if (imap_errors() || count($matches) > 100) {
                    throw new ReminderBlocked('schedule_mail_unavailable');
                }
                $overview = $matches ? @imap_fetch_overview($mailbox, implode(',', $matches), FT_UID) : [];
                if ($overview === false || count($overview) !== count($matches)) {
                    throw new ReminderBlocked('schedule_mail_unavailable');
                }

                return ['account' => $smtp['username'], 'messages' => array_map(fn ($message) => ['from' => imap_utf8($message->from ?? ''), 'at' => (int) ($message->udate ?? 0)], $overview)];
            } catch (Throwable) {
                throw new ReminderBlocked('schedule_mail_unavailable');
            } finally {
                if ($mailbox) {
                    @imap_close($mailbox);
                }
                imap_errors();
                imap_alerts();
                foreach ($timeouts as $type => $timeout) {
                    imap_timeout($type, $timeout);
                }
            }
        }
        try {
            $api = $this->service();
            $account = $api->users->getProfile('me')->getEmailAddress();
            $expected = $this->sendingChannel() === 'smtp' ? $smtp['username'] : (Integration::find('gmail')?->settings['email'] ?? '');
            if (! filter_var($account, FILTER_VALIDATE_EMAIL) || ($expected && strcasecmp($account, $expected) !== 0)) {
                throw new ReminderBlocked('schedule_mail_unavailable');
            }
            $ticketId = Ticket::where('identifier', $identifier)->value('id');
            foreach ($ticketId ? MailMessage::where('ticket_id', $ticketId)->distinct()->pluck('thread_id') : [] as $thread) {
                $this->thread($thread);
            }
            $page = $api->users_messages->listUsersMessages('me', ['q' => 'after:'.$after->timestamp.' "'.$identifier.'"', 'includeSpamTrash' => true, 'maxResults' => 100]);
            if ($page->getNextPageToken()) {
                throw new ReminderBlocked('schedule_mail_unavailable');
            }
            $messages = [];
            foreach ($page->getMessages() ?? [] as $item) {
                $message = $api->users_messages->get('me', $item->getId(), ['format' => 'metadata', 'metadataHeaders' => ['From']]);
                $from = collect($message->getPayload()?->getHeaders() ?? [])->first(fn ($header) => strcasecmp($header->getName(), 'From') === 0)?->getValue() ?? '';
                $messages[] = ['from' => $from, 'at' => intdiv((int) $message->getInternalDate(), 1000)];
            }

            return compact('account', 'messages');
        } catch (Throwable) {
            throw new ReminderBlocked('schedule_mail_unavailable');
        }
    }

    public function smtpSettings(): array
    {
        $settings = json_decode(Storage::disk('local')->get('smtp.json') ?? '{}', true);

        return ['transport' => 'smtp', 'scheme' => 'smtps', 'host' => 'smtp.gmail.com', 'port' => 465,
            'username' => is_string($settings['username'] ?? null) ? trim($settings['username']) : '',
            'password' => is_string($settings['app_password'] ?? null) ? preg_replace('/\s+/', '', $settings['app_password']) : ''];
    }

    public function sendingChannel(): ?string
    {
        if ($this->smtpSettings()['password'] !== '') {
            return 'smtp';
        }
        $integration = Integration::find('gmail');

        return ! empty($integration?->secrets['token']['access_token']) && ($integration->settings['send_enabled'] ?? false) ? 'gmail' : null;
    }

    public function client(): Client
    {
        $secrets = Integration::find('gmail')?->secrets ?? [];
        if (empty($secrets['client_id']) || empty($secrets['client_secret'])) {
            throw new RuntimeException('Gmail is not configured. Save Google OAuth credentials in Settings when ready. Nothing was sent.');
        }
        $client = new Client;
        $client->setClientId($secrets['client_id']);
        $client->setClientSecret($secrets['client_secret']);
        $client->setRedirectUri(route('gmail.callback'));
        $client->setAccessType('offline');
        $client->setPrompt('consent select_account');
        $client->setHttpClient(new \GuzzleHttp\Client(['timeout' => 30]));

        return $client;
    }

    public function service(): GoogleGmail
    {
        $integration = Integration::findOrFail('gmail');
        $secrets = $integration->secrets ?? [];
        if (empty($secrets['token']['access_token'])) {
            throw new RuntimeException('Gmail is not connected. Copy the message and send it yourself for now. Nothing was sent.');
        }
        $client = $this->client();
        $client->setAccessToken($secrets['token']);
        if ($client->isAccessTokenExpired()) {
            $refresh = $secrets['token']['refresh_token'] ?? null;
            if (! $refresh) {
                throw new RuntimeException('Reconnect Gmail in Settings. Cached messages were retained.');
            }
            $token = $client->fetchAccessTokenWithRefreshToken($refresh);
            if (isset($token['error'])) {
                throw new RuntimeException('Gmail access expired or was revoked. Reconnect in Settings.');
            }
            $secrets['token'] = array_merge($secrets['token'], $token, ['refresh_token' => $refresh]);
            $integration->update(['secrets' => $secrets]);
            $client->setAccessToken($secrets['token']);
        }

        return new GoogleGmail($client);
    }

    public function sync(): bool
    {
        $integration = Integration::findOrFail('gmail');
        $settings = $integration->settings ?? [];
        $api = $this->service();
        $account = $api->users->getProfile('me')->getEmailAddress();
        if (! empty($settings['email']) && strcasecmp($account, $settings['email']) !== 0) {
            throw new RuntimeException('The connected Gmail account changed. Reconnect the selected mailbox; cached evidence was retained.');
        }
        $settings['email'] = $account;
        $run = $settings['sync_run'] ?? [];
        $started = isset($run['started']) ? Carbon::parse($run['started']) : now();
        $cutoff = $run['cutoff'] ?? ($integration->synced_at?->subDay()->timestamp ?? now()->subDays(30)->timestamp);
        $query = $run['query'] ?? trim(($settings['query'] ?? 'in:inbox').' after:'.$cutoff);
        $page = $api->users_messages->listUsersMessages('me', array_filter(['q' => $query, 'maxResults' => 20, 'pageToken' => $run['token'] ?? null]));
        $messages = [];
        foreach ($page->getMessages() ?? [] as $reference) {
            $messages[] = $api->users_messages->get('me', $reference->getId(), ['format' => 'full']);
        }
        $this->storeMessages($messages);
        if ($page->getNextPageToken()) {
            $settings['sync_run'] = ['started' => $started->toIso8601String(), 'cutoff' => $cutoff, 'query' => $query, 'token' => $page->getNextPageToken()];
            $integration->update(['settings' => $settings, 'status' => 'syncing', 'error' => null]);

            return false;
        }
        unset($settings['sync_run']);
        $integration->update(['settings' => $settings, 'synced_at' => $started, 'status' => 'connected', 'error' => null]);
        Workspace::record('Synchronized', 'Gmail', 'Read-only preview refreshed; mailbox contents unchanged.');

        return true;
    }

    public function thread(string $id): void
    {
        $messages = $this->service()->users_threads->get('me', $id, ['format' => 'full'])->getMessages() ?? [];
        $this->storeMessages($messages);
    }

    private function storeMessages(array $messages): void
    {
        $rows = [];
        $outgoingIds = MailMessage::whereIn('remote_id', array_map(fn ($message) => 'sent:'.$message->getId(), $messages))->pluck('remote_id')->all();
        foreach ($messages as $message) {
            $headers = [];
            foreach ($message->getPayload()->getHeaders() ?? [] as $header) {
                $headers[strtolower($header->getName())] = $header->getValue();
            }
            $plain = [];
            $html = [];
            $attachments = [];
            $parts = [$message->getPayload()];
            while ($part = array_shift($parts)) {
                $parts = array_merge($parts, $part->getParts() ?? []);
                if ($part->getFilename() && $part->getBody()?->getAttachmentId()) {
                    $attachments[] = ['id' => $part->getBody()->getAttachmentId(), 'name' => $part->getFilename(), 'mime' => $part->getMimeType(), 'size' => $part->getBody()->getSize()];
                } elseif ($part->getBody()?->getData()) {
                    $text = base64_decode(strtr($part->getBody()->getData(), '-_', '+/'), true);
                    if ($text !== false && $part->getMimeType() === 'text/plain') {
                        $plain[] = $text;
                    }
                    if ($text !== false && $part->getMimeType() === 'text/html') {
                        $html[] = $text;
                    }
                }
            }
            $body = $plain ? implode("\n", $plain) : html_entity_decode(strip_tags(preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', '', implode("\n", $html))), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $remoteId = in_array('sent:'.$message->getId(), $outgoingIds, true) || in_array('SENT', $message->getLabelIds() ?? [], true) ? 'sent:'.$message->getId() : $message->getId();
            $rows[] = ['remote_id' => $remoteId, 'thread_id' => $message->getThreadId(), 'message_id' => $headers['message-id'] ?? null,
                'subject' => mb_substr($headers['subject'] ?? '(No subject)', 0, 255), 'sender' => $headers['from'] ?? 'Unknown',
                'recipients' => json_encode(['to' => $headers['to'] ?? '', 'cc' => $headers['cc'] ?? '', 'reply_to' => $headers['reply-to'] ?? '', 'headers' => $headers]),
                'body' => $body, 'attachments' => json_encode($attachments), 'received_at' => Carbon::createFromTimestampMs($message->getInternalDate())->utc()->format('Y-m-d H:i:s.v'),
                'created_at' => now()->toDateTimeString(), 'updated_at' => now()->toDateTimeString()];
        }
        if ($rows) {
            MailMessage::upsert($rows, ['remote_id'], array_values(array_diff(array_keys($rows[0]), ['remote_id', 'created_at'])));
        }
    }

    public function send(string $recipient, string $subject, string $body, string $messageId, ?int $ticketId = null): string
    {
        $smtp = $this->sendingChannel() === 'smtp';
        $smtpSettings = $this->smtpSettings();
        $settings = Integration::find('gmail')?->settings ?? [];
        if ($smtp && ! filter_var($smtpSettings['username'], FILTER_VALIDATE_EMAIL)) {
            throw new ReminderBlocked('smtp_config_invalid');
        }
        if (! $smtp && (! ($settings['send_enabled'] ?? false) || ! in_array(GoogleGmail::GMAIL_SEND, $settings['scopes'] ?? [], true))) {
            throw new RuntimeException('Gmail sending is not connected. Copy the recipient, subject and message and send manually. Nothing was sent.');
        }
        $email = (new Email)->from($smtp ? $smtpSettings['username'] : $settings['email'])->to($recipient)->subject($subject);
        $html = Str::markdown($body, ['html_input' => 'strip', 'allow_unsafe_links' => false, 'max_nesting_level' => 30]);
        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<!doctype html><html><head><meta charset="utf-8"></head><body>'.$html.'</body></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $images = iterator_to_array($document->getElementsByTagName('img'));
        $ids = [];
        foreach ($images as $image) {
            if (! preg_match('~^(?:https?://(?:127\.0\.0\.1|localhost)(?::\d+)?)?/media/([a-f0-9-]{36})$~i', $image->getAttribute('src'), $match)) {
                throw new ReminderBlocked('image_unavailable');
            }
            $ids[] = $match[1];
        }
        $files = DB::table('draft_images')->whereIn('id', array_unique($ids))->get()->keyBy('id');
        foreach ($images as $index => $image) {
            $file = $files->get($ids[$index]);
            if (! $file) {
                throw new ReminderBlocked('image_unavailable');
            }
            $part = (new DataPart($file->content, $file->name, $file->mime))->asInline();
            $email->addPart($part);
            $image->setAttribute('src', 'cid:'.$part->getContentId());
        }
        $plainDocument = clone $document;
        foreach ($plainDocument->getElementsByTagName('a') as $link) {
            $href = $link->getAttribute('href');
            if ($href && ! str_contains($link->textContent, $href)) {
                $link->appendChild($plainDocument->createTextNode(' ('.$href.')'));
            }
        }
        foreach (iterator_to_array($plainDocument->getElementsByTagName('br')) as $lineBreak) {
            $lineBreak->parentNode->replaceChild($plainDocument->createTextNode(str_starts_with($lineBreak->nextSibling?->textContent ?? '', "\n") ? '' : "\n"), $lineBreak);
        }
        foreach (iterator_to_array($plainDocument->getElementsByTagName('img')) as $image) {
            $image->parentNode->replaceChild($plainDocument->createTextNode('['.$image->getAttribute('alt').']'), $image);
        }
        foreach (['p', 'li', 'h1', 'h2', 'h3', 'blockquote', 'pre', 'tr'] as $tag) {
            foreach (iterator_to_array($plainDocument->getElementsByTagName($tag)) as $element) {
                $element->appendChild($plainDocument->createTextNode("\n"));
            }
        }
        $plain = trim($plainDocument->getElementsByTagName('body')->item(0)->textContent);
        $emailHtml = '';
        foreach ($document->getElementsByTagName('body')->item(0)->childNodes as $node) {
            $emailHtml .= $document->saveHTML($node);
        }
        $email->text($plain)->html($emailHtml);
        $email->getHeaders()->addIdHeader('Message-ID', $messageId);
        $latest = $ticketId ? MailMessage::where('ticket_id', $ticketId)->orderByDesc('received_at')->first() : null;
        if ($latest?->message_id && $latest->subject === $subject) {
            $email->getHeaders()->addIdHeader('In-Reply-To', trim($latest->message_id, '<>'));
            $email->getHeaders()->addIdHeader('References', trim($latest->message_id, '<>'));
        }
        if ($smtp) {
            $sent = Mail::build($smtpSettings)->getSymfonyTransport()->send($email);
            if (! $sent) {
                throw new RuntimeException('SMTP did not confirm acceptance. Reconcile before retrying.');
            }

            return $sent->getMessageId();
        }
        $api = $this->service();
        $message = new Message;
        if ($latest?->message_id && $latest->subject === $subject) {
            $message->setThreadId($latest->thread_id);
        }
        $message->setRaw(rtrim(strtr(base64_encode($email->toString()), '+/', '-_'), '='));
        $result = $api->users_messages->send('me', $message);
        if (! $result->getId()) {
            throw new RuntimeException('Gmail did not confirm a message ID. Reconcile before retrying.');
        }
        try {
            if ($ticketId) {
                MailMessage::updateOrCreate(['remote_id' => 'sent:'.$result->getId()], ['thread_id' => $result->getThreadId(), 'message_id' => '<'.$messageId.'>',
                    'subject' => $subject, 'sender' => $settings['email'], 'recipients' => ['to' => [$recipient]], 'body' => $body, 'attachments' => [], 'received_at' => now(), 'ticket_id' => $ticketId]);
            }
        } catch (Throwable $exception) {
            throw new RuntimeException('Gmail accepted the request but local recording failed. Reconcile before retrying.', 0, $exception);
        }

        return $result->getId();
    }

    public function reconcile(string $messageId, ?int $ticketId = null): ?string
    {
        $api = $this->service();
        $page = $api->users_messages->listUsersMessages('me', ['q' => 'in:sent rfc822msgid:'.$messageId, 'maxResults' => 2]);
        if (count($page->getMessages() ?? []) !== 1 || $page->getNextPageToken()) {
            return null;
        }
        $id = $page->getMessages()[0]->getId();
        $this->storeMessages([$api->users_messages->get('me', $id, ['format' => 'full'])]);
        if ($ticketId) {
            MailMessage::where('remote_id', 'sent:'.$id)->update(['ticket_id' => $ticketId]);
        }

        return $id;
    }
}
