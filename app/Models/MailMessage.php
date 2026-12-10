<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MailMessage extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['recipients' => 'array', 'attachments' => 'array', 'selected' => 'boolean', 'received_at' => 'immutable_datetime'];
    }
}
