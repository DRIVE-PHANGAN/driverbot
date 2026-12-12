<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $admin_user_id
 * @property string $key
 * @property array<array-key, mixed> $value
 */
#[Fillable(['admin_user_id', 'key', 'value'])]
class AdminDisplayPreference extends Model
{
    /** The only preferences the admin panel knows how to read back. */
    public const KEYS = [
        'pricing_table_colors',
        'pricing_table_color_schemes',
        'pricing_panel_order',
        'booking_panel_order',
        'finance_palette',
        'finance_palette_schemes',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['value' => 'array'];
    }
}
