<?php

namespace App\Models;

use App\Services\Reminders;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class ReminderRule extends Model
{
    public const REPLY_REASONS = [
        'reporter_comment' => 'Reporter commented after the feedback request. Follow-up paused; acceptance is a separate decision.',
        'assignee_comment' => 'The assigned developer replied. Follow-up paused; review the response.',
        'reporter_email' => 'A linked reporter email reply arrived. Follow-up paused; acceptance is a separate decision.',
        'assignee_email' => 'A linked developer email reply arrived. Follow-up paused; review the response.',
    ];

    protected $guarded = [];

    public function replyReceived(): bool
    {
        return $this->status === 'review' && in_array($this->reason, self::REPLY_REASONS, true);
    }

    public function attentionVersion(string $ticketVersion): string
    {
        return hash('sha256', json_encode([$this->status, $this->sent_at?->getTimestamp(), $this->due_at?->getTimestamp(), $this->reason, $this->recipient_role, $this->recipient_email, $this->subject, in_array($this->status, ['scheduled', 'waiting'], true) && $this->due_at?->lte(now()), $ticketVersion]));
    }

    protected function dueAt(): Attribute
    {
        return Attribute::make(set: fn ($value) => $value === null ? null : $this->fromDateTime(Reminders::workingDate(Carbon::parse($value, 'UTC'))->utc()));
    }

    public function scopeDue(Builder $query): void
    {
        $query->where('due_at', '<=', now())->whereRaw('? = 1', [(int) now()->timezone('Africa/Kigali')->isWeekday()]);
    }

    protected function casts(): array
    {
        return ['channels' => 'array', 'identity_verified' => 'boolean', 'requested_at' => 'immutable_datetime', 'due_at' => 'immutable_datetime', 'snoozed_until' => 'immutable_datetime', 'sent_at' => 'immutable_datetime'];
    }
}
