<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AgentRun extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $hidden = ['prompt', 'response'];

    protected function casts(): array
    {
        return ['progress' => 'array', 'pending_request' => 'array', 'response' => 'array'];
    }
}
