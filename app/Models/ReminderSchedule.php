<?php

namespace App\Models;

use App\Services\Reminders;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class ReminderSchedule extends Model
{
    protected $guarded = [];

    protected function nextRunAt(): Attribute
    {
        return Attribute::make(set: fn ($value) => $value === null ? null : $this->fromDateTime(Reminders::workingDate(Carbon::parse($value, 'UTC'))->utc()));
    }

    protected function casts(): array
    {
        return ['tickets' => 'array', 'outcomes' => 'array', 'enabled' => 'boolean', 'next_run_at' => 'immutable_datetime', 'checked_at' => 'immutable_datetime'];
    }
}
