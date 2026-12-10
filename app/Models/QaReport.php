<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class QaReport extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['report' => 'array'];
    }
}
