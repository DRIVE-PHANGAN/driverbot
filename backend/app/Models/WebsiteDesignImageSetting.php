<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebsiteDesignImageSetting extends Model
{
    public const ID = 1;

    protected $table = 'website_design_images';

    protected function casts(): array
    {
        return ['slots' => 'array', 'footer' => 'array', 'revision' => 'integer'];
    }
}
