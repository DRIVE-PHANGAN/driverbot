<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TimelineColorSetting extends Model
{
    public const ID = 1;

    protected function casts(): array
    {
        return ['colors' => 'array', 'revision' => 'integer'];
    }
}
