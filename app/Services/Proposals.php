<?php

namespace App\Services;

use App\Models\AiReview;
use App\Models\Integration;
use App\Models\MailMessage;
use App\Models\Proposal;
use App\Models\Ticket;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class Proposals
{
    public const IMAGE_PATTERN = '~(?:https?://(?:127\.0\.0\.1|localhost)(?::\d+)?)?/media/([0-9a-f-]{36})~i';

    public function duplicates(string $summary): array
    {
        $phrase = str_replace(['{', '}', '\\'], ' ', $summary);

        return app(YouTrack::class)->request('GET', 'issues', [
            'query' => 'project: REQ summary: {'.$phrase.'}', 'fields' => 'id,idReadable,summary,resolved', '$top' => 20,
        ]);
    }

    public function apply(Proposal $proposal): void
    {
        Cache::lock('proposal:'.$proposal->id, 120)->block(1, function () use ($proposal) {
            $proposal->refresh();
            if (! in_array($proposal->state, ['draft', 'failed'], true)) {
                throw new RuntimeException('Review this proposal first. Applied, conflicting and uncertain actions cannot be blindly retried.');
            }
            $youtrack = app(YouTrack::class);
            $ticket = $proposal->ticket_id ? Ticket::findOrFail($proposal->ticket_id) : null;
            if ($ticket) {
                $current = $youtrack->fresh($ticket->identifier);
                $youtrack->importSnapshots([$current]);
                if (YouTrack::version($current, ignoreAssigneeEmail: true) !== YouTrack::version($proposal->baseline ?? [], ignoreAssigneeEmail: true)) {
                    $proposal->update(['state' => 'conflict', 'result' => json_encode(['message' => 'The ticket changed after this draft was prepared. Compare both snapshots, then explicitly review again.', 'current' => $current], JSON_UNESCAPED_SLASHES)]);
                    Workspace::record('Proposal conflict', $ticket->identifier, 'Review required', ['proposal' => $proposal->id]);

                    return;
                }
            }
            $data = $proposal->data;
            if (! empty($data['intake_review_id'])) {
                $review = AiReview::findOrFail($data['intake_review_id']);
                if (! app(AiReviews::class)->intakeReady($review)) {
                    throw new RuntimeException(__('The source investigation is incomplete. Review its findings before publishing.'));
                }
                app(Handoffs::class)->validatePublicText($data['description'] ?? $data['text'] ?? '', $review->result['report']);
            }
            if ($proposal->kind === 'create' && empty($data['duplicates_reviewed'])) {
                throw new RuntimeException('Search for duplicates and acknowledge the results before creating this ticket.');
            }
            $imageText = $data['description'] ?? $data['text'] ?? '';
            preg_match_all(self::IMAGE_PATTERN, $imageText, $matches);
            $images = DB::table('draft_images')->whereIn('id', array_unique($matches[1]))->get(['id', 'mime'])->keyBy('id');
            if ($images->count() !== count(array_unique($matches[1]))) {
                throw new RuntimeException('A pasted image is missing locally. Add it again before publishing.');
            }
            $description = $proposal->kind === 'create' ? $this->creationDescription($data) : '';
            $initialDescription = preg_replace_callback(self::IMAGE_PATTERN, fn ($match) => $this->imageFilename($images->get($match[1])), $description);
            if (! Proposal::whereKey($proposal->id)->whereIn('state', ['draft', 'failed'])->update(['state' => 'applying', 'result' => 'Dispatch started. If interrupted, reconcile before retrying.'])) {
                throw new RuntimeException('This action has already been claimed.');
            }
            try {
                if ($proposal->kind === 'comment') {
                    try {
                        $data['text'] = $this->uploadImages($proposal, $ticket->remote_id, $data['text']);
                    } catch (Throwable) {
                        $proposal->update(['state' => 'failed', 'result' => 'The comment was not posted because images could not be confirmed. Retry only after reviewing; uploaded images are reconciled by their unique names.']);

                        return;
                    }
                }
                $result = match ($proposal->kind) {
                    'create' => $youtrack->request('POST', 'issues?fields=id,idReadable,summary', [
                        'project' => ['id' => Integration::findOrFail('youtrack')->settings['project']['id']],
                        'summary' => $data['summary'],
                        'description' => $initialDescription,
                        'customFields' => $data['customFields'] ?? [],
                    ]),
                    'comment' => $youtrack->request('POST', 'issues/'.$ticket->remote_id.'/comments?fields=id,text,visibility(permittedGroups(id,name),permittedUsers(id,login))', ['text' => $data['text'], 'visibility' => ['$type' => 'UnlimitedVisibility']]),
                    'update' => $youtrack->request('POST', 'issues/'.$ticket->remote_id.'?fields=id,idReadable,customFields(id,name,value(id,name))', ['customFields' => $data['customFields']]),
                    'tag' => $youtrack->request($data['operation'] === 'remove' ? 'DELETE' : 'POST', 'issues/'.$ticket->remote_id.'/tags'.($data['operation'] === 'remove' ? '/'.rawurlencode($data['tag_id']) : ''), $data['operation'] === 'remove' ? [] : ['id' => $data['tag_id']]),
                    'link' => $youtrack->mcp('link_issues', ['issueId' => $ticket->identifier, 'targetIssueId' => $data['target'], 'linkType' => $data['link_type']]),
                    default => throw new RuntimeException('Unknown proposal type.'),
                };
                $proposal->update(['state' => 'applied', 'result' => json_encode($result, JSON_UNESCAPED_SLASHES)]);
                if ($proposal->kind === 'comment' && (isset($data['review_tag']) || isset($data['status_change']))) {
                    if (isset($data['review_tag'])) {
                        $result['review_tag_pending'] = true;
                    }
                    if (isset($data['status_change'])) {
                        $result['status_pending'] = true;
                    }
                    $proposal->update(['result' => json_encode($result, JSON_UNESCAPED_SLASHES)]);
                    try {
                        $this->finishCommentAction($proposal, false);
                    } catch (Throwable $exception) {
                        $result = json_decode($proposal->fresh()->result, true);
                        $result['message'] = __('Reply posted. Ticket changes are not finished: :reason', ['reason' => $exception->getMessage()]);
                        $proposal->update(['result' => json_encode($result, JSON_UNESCAPED_SLASHES)]);
                    }
                }
                if ($proposal->kind === 'create' && $images->isNotEmpty()) {
                    try {
                        $completeDescription = $this->uploadImages($proposal, $result['id'], $description);
                        if ($completeDescription !== $initialDescription) {
                            $youtrack->request('POST', 'issues/'.$result['id'], ['description' => $completeDescription]);
                        }
                    } catch (Throwable) {
                        $result['images_pending'] = true;
                        $result['image_baseline'] = $initialDescription;
                        $result['message'] = 'Ticket created. Some images still need finishing. Retry images on this ticket; do not create another ticket.';
                        $proposal->update(['result' => json_encode($result, JSON_UNESCAPED_SLASHES)]);
                    }
                }
                Workspace::record('Published '.$proposal->kind, $ticket?->identifier ?? ($result['idReadable'] ?? 'New REQ ticket'), 'Remote accepted', ['proposal' => $proposal->id, 'source' => $data['source'] ?? null]);
                $this->refreshSource($proposal);
            } catch (ConnectionException $exception) {
                $proposal->update(['state' => 'uncertain', 'result' => 'Connection ended without a confirmed outcome. Inspect YouTrack for this exact action before retrying.']);
                Workspace::record('Published '.$proposal->kind, $ticket?->identifier ?? 'New ticket', 'Uncertain', ['proposal' => $proposal->id]);
            } catch (Throwable $exception) {
                $rejected = in_array((int) $exception->getCode(), [400, 401, 403, 404, 405, 409, 422], true);
                $proposal->update(['state' => $rejected ? 'failed' : 'uncertain', 'result' => $rejected ? $exception->getMessage() : 'The remote action was not confirmed. Inspect YouTrack and workflow effects before retrying; it has not been shown as applied.']);
                Workspace::record('Published '.$proposal->kind, $ticket?->identifier ?? 'New ticket', 'Not confirmed', ['proposal' => $proposal->id]);
            }
        });
    }

    public function refreshSource(Proposal $proposal): bool
    {
        $proposal->refresh();
        if ($proposal->state !== 'applied') {
            throw new RuntimeException(__('Only a confirmed action can refresh its published ticket here.'));
        }
        $result = json_decode($proposal->result ?? '', true) ?: [];
        try {
            $ticket = $proposal->ticket_id ? Ticket::findOrFail($proposal->ticket_id) : null;
            $remoteId = $ticket?->remote_id ?? $result['id'];
            $ids = [$remoteId];
            if ($proposal->kind === 'link') {
                $ids[] = $proposal->data['target'];
            }
            app(YouTrack::class)->importMatches($ids);
            if (! $ticket) {
                $proposal->ticket_id = Ticket::where('remote_id', $remoteId)->value('id');
            }
            unset($result['source_refresh_pending']);
            $proposal->result = json_encode($result, JSON_UNESCAPED_SLASHES);
            $proposal->save();
            if ($proposal->kind === 'create' && $proposal->mail_message_id) {
                MailMessage::whereKey($proposal->mail_message_id)->update(['ticket_id' => $proposal->ticket_id]);
            }

            return true;
        } catch (Throwable) {
            $result['source_refresh_pending'] = true;
            $proposal->update(['result' => json_encode($result, JSON_UNESCAPED_SLASHES)]);

            return false;
        }
    }

    private function creationDescription(array $data): string
    {
        return $data['description']."\n\nOriginal requester: ".($data['requester'] ?: 'Not verified')."\nSource: ".($data['source'] ?: 'Manual request')."\nAPI reporter is the connected account; original requester is attributed above.\nProduct Desk reference: ".$data['reference'];
    }

    public function finishCommentAction(Proposal $proposal, bool $refreshSource = true): void
    {
        $proposal->refresh();
        $result = json_decode($proposal->result ?? '', true);
        if (! $proposal->commentChangesPending() || empty($result['id'])) {
            throw new RuntimeException(__('A posted reply with unfinished ticket changes is needed.'));
        }
        $ticket = Ticket::findOrFail($proposal->ticket_id);
        $api = app(YouTrack::class);
        $current = $api->fresh($ticket->identifier);
        $oldComments = collect($proposal->baseline['comments'] ?? [])->reject(fn ($comment) => ($comment['id'] ?? null) === $result['id'])->values()->all();
        $newComments = collect($current['comments'] ?? [])->reject(fn ($comment) => ($comment['id'] ?? null) === $result['id'])->values()->all();
        $conversationChanged = YouTrack::version($oldComments) !== YouTrack::version($newComments);
        if (! empty($result['status_pending'])) {
            $field = $proposal->data['status_change'];
            $targetId = $field['value']['id'];
            $currentId = collect($current['customFields'] ?? [])->firstWhere('id', $field['id'])['value']['id'] ?? null;
            if ($currentId !== $targetId) {
                $baselineId = collect($proposal->baseline['customFields'] ?? [])->firstWhere('id', $field['id'])['value']['id'] ?? null;
                if ($currentId !== $baselineId || $conversationChanged) {
                    throw new RuntimeException(__('The status or conversation changed after the reply. Read the latest ticket, then review the remaining changes.'));
                }
                $api->request('POST', 'issues/'.$ticket->remote_id.'?fields=id,idReadable,customFields(id,name,value(id,name))', ['customFields' => [array_replace($field, ['value' => ['id' => $targetId]])]]);
                $current = $api->fresh($ticket->identifier);
                if ((collect($current['customFields'] ?? [])->firstWhere('id', $field['id'])['value']['id'] ?? null) !== $targetId) {
                    throw new RuntimeException(__('The status change was not confirmed. Check YouTrack before trying again.'));
                }
            }
            unset($result['status_pending']);
            $proposal->update(['result' => json_encode($result, JSON_UNESCAPED_SLASHES)]);
        }
        if (! empty($result['review_tag_pending'])) {
            $newComments = collect($current['comments'] ?? [])->reject(fn ($comment) => ($comment['id'] ?? null) === $result['id'])->values()->all();
            $conversationChanged = YouTrack::version($oldComments) !== YouTrack::version($newComments);
            if (($proposal->data['review_action'] ?? '') === 'reporter' && $conversationChanged) {
                throw new RuntimeException(__('A new reply arrived. Read it before asking the reporter for another answer.'));
            }
            $tag = $proposal->data['review_tag'];
            $present = collect($current['tags'] ?? [])->pluck('id');
            if (! $present->contains($tag['id'])) {
                $api->request('POST', 'issues/'.$ticket->remote_id.'/tags', ['id' => $tag['id']]);
            }
            foreach (array_intersect($tag['remove_ids'], $present->all()) as $id) {
                $api->request('DELETE', 'issues/'.$ticket->remote_id.'/tags/'.rawurlencode($id));
            }
            unset($result['review_tag_pending']);
        }
        unset($result['message']);
        $proposal->update(['result' => json_encode($result, JSON_UNESCAPED_SLASHES)]);
        if ($refreshSource) {
            $this->refreshSource($proposal);
        }
    }

    private function imageFilename(object $image): string
    {
        return 'pasted-'.$image->id.'.'.match ($image->mime) {
            'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp', default => 'png'
        };
    }

    private function uploadImages(Proposal $proposal, string $issueId, string $text): string
    {
        preg_match_all(self::IMAGE_PATTERN, $text, $matches);
        if (! $matches[1]) {
            return $text;
        }
        $api = app(YouTrack::class);
        $existing = collect($api->pages('issues/'.$issueId.'/attachments', ['fields' => 'id,name']))->keyBy('name');
        $mapping = $proposal->data['image_uploads'] ?? [];
        foreach (DB::table('draft_images')->whereIn('id', array_unique($matches[1]))->cursor() as $image) {
            if (isset($mapping[$image->id])) {
                continue;
            }
            $name = $this->imageFilename($image);
            $attachment = $existing->get($name);
            if (! $attachment) {
                $response = Http::withToken(Integration::findOrFail('youtrack')->secrets['token'])->acceptJson()->timeout(45)
                    ->attach('upload', $image->content, $name, ['Content-Type' => $image->mime])
                    ->post('https://bildaudigital.youtrack.cloud/api/issues/'.rawurlencode($issueId).'/attachments?fields=id,name');
                if (! $response->successful() || empty($response->json('0.id'))) {
                    throw new RuntimeException('Image upload was not confirmed.');
                }
                $attachment = $response->json('0');
            }
            $mapping[$image->id] = ['id' => $attachment['id'], 'name' => $attachment['name']];
            $proposal->update(['data' => array_merge($proposal->data, ['image_uploads' => $mapping])]);
        }

        return preg_replace_callback(self::IMAGE_PATTERN, fn ($match) => $mapping[$match[1]]['name'], $text);
    }

    public function retryImages(Proposal $proposal): void
    {
        Cache::lock('proposal:'.$proposal->id, 120)->block(1, function () use ($proposal) {
            $proposal->refresh();
            $result = json_decode($proposal->result ?? '', true);
            if ($proposal->kind !== 'create' || $proposal->state !== 'applied' || empty($result['images_pending']) || empty($result['id'])) {
                throw new RuntimeException('Only images pending on an already-created ticket can be retried here.');
            }
            $api = app(YouTrack::class);
            $current = $api->fresh($result['idReadable']);
            $text = $this->creationDescription($proposal->data);
            preg_match_all(self::IMAGE_PATTERN, $text, $matches);
            $images = DB::table('draft_images')->whereIn('id', array_unique($matches[1]))->get(['id', 'mime'])->keyBy('id');
            $expected = preg_replace_callback(self::IMAGE_PATTERN, fn ($match) => $proposal->data['image_uploads'][$match[1]]['name'] ?? $this->imageFilename($images->get($match[1])), $text);
            if (! in_array($current['description'] ?? '', [$result['image_baseline'], $expected], true)) {
                throw new RuntimeException('The ticket description changed. Review it in YouTrack before finishing images; nothing was overwritten.');
            }
            $complete = $this->uploadImages($proposal, $result['id'], $text);
            if (($current['description'] ?? '') !== $complete) {
                $api->request('POST', 'issues/'.$result['id'], ['description' => $complete]);
            }
            unset($result['images_pending'], $result['image_baseline'], $result['message']);
            $proposal->update(['result' => json_encode($result, JSON_UNESCAPED_SLASHES)]);
            Workspace::record('Finished ticket images', $result['idReadable'], 'Existing ticket updated; no new ticket created.');
            $this->refreshSource($proposal);
        });
    }
}
