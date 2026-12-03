<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $revision
 * @property array<string, array<string, string>> $draft_content
 * @property array<string, array<string, string>> $published_content
 * @property CarbonImmutable|null $published_at
 */
class BotTextSetting extends Model
{
    public $incrementing = false;

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'draft_content' => 'array',
            'published_content' => 'array',
            'published_at' => 'immutable_datetime',
        ];
    }
}
