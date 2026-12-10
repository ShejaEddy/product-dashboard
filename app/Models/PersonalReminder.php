<?php

namespace App\Models;

use App\Services\Reminders;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class PersonalReminder extends Model
{
    protected $guarded = [];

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
        return ['due_at' => 'immutable_datetime', 'last_contacted_at' => 'immutable_datetime', 'interval_days' => 'integer'];
    }

    public function attentionVersion(): string
    {
        return hash('sha256', json_encode([$this->status, $this->due_at->getTimestamp(), $this->last_contacted_at?->getTimestamp(), $this->due_at->lte(now())]));
    }
}
