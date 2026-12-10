<?php

namespace App\Services;

use App\Models\Integration;
use App\Models\Proposal;
use App\Models\Ticket;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class YouTrack
{
    public const FIELDS = 'id,idReadable,summary,description,created,updated,resolved,reporter(id,login,fullName,email),customFields(id,name,$type,value(id,name,login,fullName,email,isResolved)),tags(id,name,color(background,foreground)),attachments(id,name,url,mimeType,size),links(id,direction,linkType(name),issues(id,idReadable,summary))';

    public function request(string $method, string $path, array $data = []): array
    {
        $integration = Integration::find('youtrack');
        $secrets = $integration?->secrets ?? [];
        if (empty($secrets['token'])) {
            throw new RuntimeException('Connect YouTrack in Settings or import the existing MCP connection.');
        }
        $response = Http::withToken($secrets['token'])->acceptJson()->timeout(45)
            ->send($method, 'https://bildaudigital.youtrack.cloud/api/'.$path, $method === 'GET' ? ['query' => $data] : ['json' => $data]);
        if (! $response->successful()) {
            $reason = $response->json('error_description');
            if (is_string($reason) && in_array($response->status(), [400, 401, 403, 404, 405, 409, 422, 429], true)) {
                throw new RuntimeException(__('YouTrack rejected this request (HTTP :status): :reason', ['status' => $response->status(), 'reason' => Str::limit(strip_tags($reason), 500)]), $response->status());
            }
            throw new RuntimeException(match ($response->status()) {
                401, 403 => 'YouTrack access expired or is insufficient. Reconnect or check permissions; cached tickets are retained.',
                404 => 'YouTrack resource is unavailable. Check access before treating it as deleted.',
                default => 'YouTrack request failed (HTTP '.$response->status().'). Refresh and review before retrying.',
            }, $response->status());
        }

        return $response->json() ?? [];
    }

    public function download(Ticket $ticket, string $attachment)
    {
        $file = $this->request('GET', 'issues/'.rawurlencode($ticket->remote_id).'/attachments/'.rawurlencode($attachment), ['fields' => 'id,name,url,mimeType']);
        $url = $file['url'] ?? '';
        if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            $url = 'https://bildaudigital.youtrack.cloud'.$url;
        }
        abort_unless(parse_url($url, PHP_URL_SCHEME) === 'https' && parse_url($url, PHP_URL_HOST) === 'bildaudigital.youtrack.cloud', 502);
        $response = Http::withToken(Integration::findOrFail('youtrack')->secrets['token'])->timeout(45)->withoutRedirecting()->get($url);
        abort_unless($response->successful(), 502);
        $mime = $file['mimeType'] ?? 'application/octet-stream';
        $inline = in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/avif'], true);
        $name = preg_replace('/[^\pL\pN._-]/u', '_', $file['name'] ?? 'attachment');

        return response($response->body())->header('Content-Type', $inline ? $mime : 'application/octet-stream')->header('Content-Disposition', ($inline ? 'inline' : 'attachment').'; filename="'.$name.'"')->header('X-Content-Type-Options', 'nosniff')->header('Cache-Control', 'private, max-age=300');
    }

    public function mcp(string $name, array $arguments): array
    {
        $secrets = Integration::findOrFail('youtrack')->secrets;
        $client = Http::withToken($secrets['token'])->withHeaders(['Accept' => 'application/json, text/event-stream'])->timeout(45);
        $url = 'https://bildaudigital.youtrack.cloud/mcp';
        $initial = $client->post($url, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-03-26', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'Bildau Product Desk', 'version' => '1.0'],
        ]]);
        if (! $initial->successful()) {
            throw new RuntimeException('The configured YouTrack MCP server could not initialize. Check connection access.');
        }
        if ($initial->header('Mcp-Session-Id')) {
            $client = $client->withHeaders(['Mcp-Session-Id' => $initial->header('Mcp-Session-Id')]);
        }
        $client->post($url, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
        $response = $client->post($url, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]]);
        $payload = $response->json();
        if (! is_array($payload)) {
            foreach (preg_split('/\r?\n/', $response->body()) as $line) {
                if (str_starts_with($line, 'data: ')) {
                    $candidate = json_decode(substr($line, 6), true);
                    if (($candidate['id'] ?? null) === 2) {
                        $payload = $candidate;
                    }
                }
            }
        }
        if (! $response->successful() || isset($payload['error']) || ($payload['result']['isError'] ?? false)) {
            throw new RuntimeException('YouTrack MCP tool failed. No change has been confirmed.');
        }
        $content = collect($payload['result']['content'] ?? [])->where('type', 'text')->pluck('text')->implode("\n");

        return json_decode($content, true) ?? ['text' => $content];
    }

    public function pages(string $path, array $query): array
    {
        $items = [];
        for ($offset = 0; ; $offset += count($page)) {
            $page = $this->request('GET', $path, $query + ['$top' => 100, '$skip' => $offset]);
            $items = array_merge($items, $page);
            if (count($page) === 0) {
                return $items;
            }
        }
    }

    public function discover(): void
    {
        $schema = $this->mcp('get_issue_fields_schema', ['projectKey' => 'REQ']);
        $projects = $this->pages('admin/projects', ['fields' => 'id,name,shortName']);
        $project = collect($projects)->firstWhere('shortName', 'REQ');
        if (! $project) {
            throw new RuntimeException('REQ is not accessible to this account. Check project access.');
        }
        $fields = $this->pages('admin/projects/'.$project['id'].'/customFields', ['fields' => 'id,$type,field(id,name,fieldType(id,valueType,isMultiValue)),bundle(id,values(id,name,login,fullName,isResolved),aggregatedUsers(id,login,fullName)),canBeEmpty']);
        $sample = $this->request('GET', 'issues', ['query' => 'project: REQ', 'fields' => 'id', '$top' => 1]);
        if ($sample) {
            $accessible = $this->pages('issues/'.$sample[0]['id'].'/customFields', [
                'fields' => 'id,name,$type,projectCustomField(id,$type,field(id,name),bundle(id,values(id,name,isResolved),aggregatedUsers(id,login,fullName)))',
            ]);
            $fields = array_map(fn ($field) => array_merge($field['projectCustomField'], ['issue_type' => $field['$type']]), $accessible);
        }
        foreach ($fields as &$field) {
            if (($field['field']['name'] ?? '') === 'Assignee' && isset($field['bundle']['aggregatedUsers'])) {
                $field['bundle']['values'] = $field['bundle']['aggregatedUsers'];
            }
        }
        unset($field);
        $tags = $this->pages('issueTags', ['fields' => 'id,name,color(background,foreground)']);
        $integration = Integration::findOrFail('youtrack');
        $integration->update(['settings' => array_merge($integration->settings ?? [], ['project' => $project, 'schema' => $schema, 'fields' => $fields, 'tags' => $tags]), 'status' => 'connected', 'error' => null]);
        try {
            $workflows = $this->pages('admin/projects/'.$project['id'].'/workflows', ['fields' => 'id,name,title,rules(id,title,ruleType,enabled)']);
            $integration->update(['settings' => array_merge($integration->settings, ['workflows' => $workflows, 'workflow_access' => 'Metadata accessible; review source workflow effects before publishing changes.'])]);
        } catch (RuntimeException) {
            $integration->update(['settings' => array_merge($integration->settings, ['workflow_access' => 'Workflow definitions are not accessible to this account. Inspect existing workflow behavior in YouTrack before approving field changes.'])]);
        }
        Workspace::record('Connection verified', 'YouTrack MCP + API', 'Read-only discovery complete');
    }

    public function fresh(string $identifier): array
    {
        $issue = $this->request('GET', 'issues/'.rawurlencode($identifier), ['fields' => self::FIELDS]);
        $issue['attachments'] = $this->pages('issues/'.rawurlencode($identifier).'/attachments', ['fields' => 'id,name,url,mimeType,size']);
        $issue['comments'] = $this->pages('issues/'.rawurlencode($identifier).'/comments', ['fields' => 'id,text,created,updated,deleted,author(id,login,fullName),attachments(id,name,url,mimeType,size)']);

        return $issue;
    }

    public static function version(array $issue, bool $ignoreAssigneeEmail = false): string
    {
        $canonicalize = function (array $value) use (&$canonicalize, $ignoreAssigneeEmail): array {
            if ($ignoreAssigneeEmail && ($value['name'] ?? null) === 'Assignee' && isset($value['value']['id'])) {
                unset($value['value']['email']);
            }
            if (isset($value['id'], $value['mimeType'])) {
                unset($value['url'], $value['thumbnailURL']);
            }
            foreach ($value as &$item) {
                if (is_array($item)) {
                    $item = $canonicalize($item);
                }
            }
            unset($item);
            if (array_is_list($value)) {
                if ($value && count(array_filter($value, fn ($item) => is_array($item) && isset($item['id']))) === count($value)) {
                    usort($value, fn ($left, $right) => strcmp($left['id'], $right['id']));
                }
            } else {
                ksort($value);
            }

            return $value;
        };

        return hash('sha256', json_encode($canonicalize($issue)));
    }

    private function ticketRow(array $issue, ?Ticket $old): array
    {
        $fields = collect($issue['customFields'])->keyBy('name');
        $version = self::version(array_diff_key($issue, ['activityHistory' => true]));

        return [
            'remote_id' => $issue['id'], 'identifier' => $issue['idReadable'], 'summary' => $issue['summary'], 'description' => $issue['description'],
            'status' => $fields->get('Status')['value']['name'] ?? null,
            'priority' => $fields->get('Priority')['value']['name'] ?? null,
            'resolved' => ! empty($issue['resolved']), 'reporter' => json_encode($issue['reporter']),
            'assignee' => json_encode($fields->get('Assignee')['value'] ?? null), 'tags' => json_encode($issue['tags']),
            'payload' => json_encode(array_diff_key($issue, ['activityHistory' => true])), 'comments' => json_encode($issue['comments']), 'activities' => json_encode($issue['activityHistory']),
            'source_created_at' => Carbon::createFromTimestampMs($issue['created'])->utc()->format('Y-m-d H:i:s.v'),
            'source_updated_at' => Carbon::createFromTimestampMs($issue['updated'])->utc()->format('Y-m-d H:i:s.v'),
            'synced_at' => now()->toDateTimeString(), 'version' => $version, 'deleted_at' => null,
            'next_actor' => Ticket::STATUS_ACTORS[$fields->get('Status')['value']['name'] ?? ''] ?? ($old && $old->version === $version ? $old->next_actor : 'Unclear'),
            'created_at' => now()->toDateTimeString(), 'updated_at' => now()->toDateTimeString(),
        ];
    }

    public function importMatches(array $ids): void
    {
        foreach (array_chunk($ids, 50) as $chunk) {
            $issues = [];
            foreach ($chunk as $id) {
                $issues[] = $this->fresh($id);
            }
            $this->importSnapshots($issues);
        }
    }

    public function importSnapshots(array $issues): void
    {
        foreach (array_chunk($issues, 50) as $chunk) {
            $rows = [];
            $existing = Ticket::withTrashed()->whereIn('remote_id', array_column($chunk, 'id'))->get(['id', 'remote_id', 'version', 'next_actor', 'activities'])->keyBy('remote_id');
            foreach ($chunk as $issue) {
                $old = $existing->get($issue['id']);
                $issue['activityHistory'] = $old?->version === self::version($issue) ? $old->activities : null;
                $rows[] = $this->ticketRow($issue, $old);
            }
            if ($rows) {
                Ticket::upsert($rows, ['remote_id'], array_values(array_diff(array_keys($rows[0]), ['remote_id', 'created_at'])));
                app(Reminders::class)->reviewManualReplies(Ticket::whereIn('remote_id', array_column($rows, 'remote_id'))->pluck('id')->all());
            }
        }
    }

    public function sync(): bool
    {
        $integration = Integration::findOrFail('youtrack');
        if (empty($integration->settings['project'])) {
            $this->discover();
            $integration->refresh();
        }
        $run = $integration->settings['sync_run'] ?? null;
        $started = $run ? Carbon::parse($run['started']) : now();
        $since = $integration->synced_at?->subDay()->format('Y-m-d');
        $query = $since
            ? 'project: REQ updated: '.$since.' .. * sort by: created asc'
            : 'project: REQ sort by: created asc and (#Unresolved or updated: '.now()->subDays(30)->format('Y-m-d').' .. *)';
        $query = $run['query'] ?? $query;
        $offset = $run['offset'] ?? 0;
        $page = $this->request('GET', 'issues', ['query' => $query, 'fields' => self::FIELDS, '$top' => 10, '$skip' => $offset]);
        $rows = [];
        $existing = Ticket::withTrashed()->whereIn('remote_id', array_column($page, 'id'))->get(['id', 'remote_id', 'version', 'next_actor', 'source_updated_at', 'activities'])->keyBy('remote_id');
        foreach ($page as $issue) {
            $issue['comments'] = $this->pages('issues/'.$issue['id'].'/comments', ['fields' => 'id,text,created,updated,deleted,author(id,login,fullName),attachments(id,name,url,mimeType,size)']);
            if (! $existing->get($issue['id']) || $existing->get($issue['id'])->source_updated_at->getTimestampMs() !== $issue['updated'] || $existing->get($issue['id'])->activities === null) {
                $issue['attachments'] = $this->pages('issues/'.$issue['id'].'/attachments', ['fields' => 'id,name,url,mimeType,size']);
                $issue['activityHistory'] = $this->pages('issues/'.$issue['id'].'/activities', [
                    'categories' => 'CustomFieldCategory,IssueCreatedCategory,IssueResolvedCategory',
                    'fields' => 'id,timestamp,$type,author(id,login,fullName),field(name),added(name,id),removed(name,id)',
                ]);
            } else {
                $issue['activityHistory'] = $existing->get($issue['id'])->activities;
            }
            $rows[] = $this->ticketRow($issue, $existing->get($issue['id']));
        }
        if ($rows) {
            Ticket::upsert($rows, ['remote_id'], array_values(array_diff(array_keys($rows[0]), ['remote_id', 'created_at'])));
            app(Reminders::class)->reviewManualReplies(Ticket::whereIn('remote_id', array_column($rows, 'remote_id'))->pluck('id')->all());
            $createdFromMail = Proposal::where('kind', 'create')->where('state', 'applied')->whereNotNull('mail_message_id')
                ->whereIn(DB::raw("json_extract(result, '$.id')"), array_column($rows, 'remote_id'))->get(['mail_message_id', 'result']);
            if ($createdFromMail->isNotEmpty()) {
                $localIds = Ticket::whereIn('remote_id', array_column($rows, 'remote_id'))->pluck('id', 'remote_id');
                $cases = [];
                $messageIds = [];
                foreach ($createdFromMail as $proposal) {
                    $remoteId = json_decode($proposal->result, true)['id'];
                    $cases[] = 'WHEN '.(int) $proposal->mail_message_id.' THEN '.(int) $localIds[$remoteId];
                    $messageIds[] = (int) $proposal->mail_message_id;
                }
                DB::table('mail_messages')->whereIn('id', $messageIds)->update(['ticket_id' => DB::raw('CASE id '.implode(' ', $cases).' END')]);
            }

        }
        if (count($page) > 0) {
            $settings = $integration->settings;
            $settings['sync_run'] = ['started' => $started->toIso8601String(), 'query' => $query, 'offset' => $offset + count($page)];
            $integration->update(['settings' => $settings, 'status' => 'syncing', 'error' => null]);

            return false;
        }
        $this->reconcileRemoved();
        $settings = $integration->settings;
        unset($settings['sync_run']);
        $integration->update(['settings' => $settings, 'synced_at' => $started, 'status' => 'connected', 'error' => null]);
        Workspace::record('Synchronized', 'YouTrack REQ', 'Complete', ['since' => $since ?? 'Unresolved + recently resolved']);

        return true;
    }

    public function reconcileRemoved(): void
    {
        $open = collect($this->pages('issues', ['query' => 'project: REQ #Unresolved', 'fields' => 'id']))->pluck('id')->all();
        $removed = [];
        $stale = [];
        foreach (Ticket::where('resolved', false)->whereNotIn('remote_id', $open)->pluck('identifier', 'remote_id') as $remoteId => $identifier) {
            try {
                $issue = $this->request('GET', 'issues/'.$remoteId, ['fields' => 'id,resolved,project(shortName)']);
                ($issue['project']['shortName'] ?? null) === 'REQ' ? $stale[] = $remoteId : $removed[$remoteId] = $identifier;
            } catch (RuntimeException $exception) {
                if ($exception->getCode() !== 404) {
                    throw $exception;
                }
                $removed[$remoteId] = $identifier;
            }
        }
        $this->importMatches($stale);
        if ($removed) {
            Ticket::whereIn('remote_id', array_keys($removed))->delete();
            Workspace::record('Removed tickets missing from YouTrack', implode(', ', $removed), 'Deleted or moved out of REQ; local history retained', ['identifiers' => array_values($removed)], 'youtrack-removed:'.hash('sha256', implode(',', array_keys($removed))));
        }
    }

    public function history(Ticket $ticket): void
    {
        $activities = $this->pages('issues/'.$ticket->remote_id.'/activities', [
            'categories' => 'CustomFieldCategory,CommentsCategory,IssueCreatedCategory,IssueResolvedCategory,TagsCategory',
            'fields' => 'id,timestamp,$type,author(id,login,fullName),field(name),added(name,id,text),removed(name,id,text)',
        ]);
        $ticket->update(['activities' => $activities]);
    }
}
