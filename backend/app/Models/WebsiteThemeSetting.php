<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebsiteThemeSetting extends Model
{
    public const ID = 1;

    protected function casts(): array
    {
        return ['theme' => 'array', 'revision' => 'integer'];
    }
}
