<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DailyReview extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['opening' => 'array', 'latest' => 'array'];
    }
}
