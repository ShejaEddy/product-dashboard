<?php

namespace App\Models;

use App\Services\YouTrack;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class Proposal extends Model
{
    public const DELETABLE_STATES = ['draft', 'failed', 'conflict'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['data' => 'array', 'baseline' => 'array'];
    }

    public function commentChangesPending(): bool
    {
        $result = json_decode($this->result ?? '', true) ?: [];

        return $this->kind === 'comment' && $this->state === 'applied' && (! empty($result['status_pending']) || ! empty($result['review_tag_pending']));
    }

    public function sourceRefreshPending(): bool
    {
        $result = json_decode($this->result ?? '', true) ?: [];
        if (isset($result['batch_id'])) {
            $result = json_decode($result['outcome'] ?? '', true) ?: [];
        }

        return ! empty($result['source_refresh_pending']);
    }

    public function conflictChanges(): array
    {
        $current = json_decode($this->result ?? '', true)['current'] ?? null;
        if ($this->state !== 'conflict' || ! is_array($current)) {
            return [];
        }
        $display = function ($value) use (&$display): string {
            if ($value === null || $value === []) {
                return __('None');
            }
            if (is_bool($value)) {
                return __($value ? 'Yes' : 'No');
            }
            if (is_array($value)) {
                if (array_is_list($value)) {
                    return implode("\n", array_map($display, $value));
                }

                return (string) ($value['name'] ?? $value['text'] ?? $value['presentation'] ?? $value['idReadable'] ?? $value['id'] ?? __('Changed details'));
            }

            return (string) $value;
        };
        $before = collect($this->baseline['customFields'] ?? [])->keyBy('name')->all();
        $after = collect($current['customFields'] ?? [])->keyBy('name')->all();
        $changes = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $name) {
            if (YouTrack::version($before[$name] ?? [], ignoreAssigneeEmail: true) !== YouTrack::version($after[$name] ?? [], ignoreAssigneeEmail: true)) {
                $changes[] = ['name' => $name, 'before' => $display($before[$name]['value'] ?? null), 'after' => $display($after[$name]['value'] ?? null)];
            }
        }
        foreach (['summary' => 'Ticket title', 'description' => 'Ticket description', 'tags' => 'Tags', 'comments' => 'Changed conversation entries', 'attachments' => 'Attachments', 'reporter' => 'Reporter', 'resolved' => 'Resolved', 'links' => 'Linked tickets', 'updated' => 'Last updated'] as $key => $name) {
            $old = $this->baseline[$key] ?? null;
            $new = $current[$key] ?? null;
            if (YouTrack::version(['value' => $old]) !== YouTrack::version(['value' => $new])) {
                if ($key === 'comments') {
                    $oldEntries = collect($old ?? [])->keyBy('id');
                    $newEntries = collect($new ?? [])->keyBy('id');
                    $old = $oldEntries->filter(fn ($entry, $id) => YouTrack::version($entry) !== YouTrack::version($newEntries->get($id, [])))->values()->all();
                    $new = $newEntries->filter(fn ($entry, $id) => YouTrack::version($entry) !== YouTrack::version($oldEntries->get($id, [])))->values()->all();
                }
                $changes[] = ['name' => $name, 'before' => $key === 'updated' && $old ? Carbon::createFromTimestampMs($old)->timezone('Africa/Kigali')->translatedFormat('d M Y, H:i') : $display($old), 'after' => $key === 'updated' && $new ? Carbon::createFromTimestampMs($new)->timezone('Africa/Kigali')->translatedFormat('d M Y, H:i') : $display($new)];
            }
        }

        return $changes;
    }
}
