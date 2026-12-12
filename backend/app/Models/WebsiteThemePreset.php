<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebsiteThemePreset extends Model
{
    protected $fillable = ['name', 'theme', 'created_by_admin_id'];

    protected function casts(): array
    {
        return ['theme' => 'array'];
    }
}
