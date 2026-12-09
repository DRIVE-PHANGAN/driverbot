<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\AdminDisplayPreference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Stores an administrator's own display preferences; nobody can read or change another person's. */
class DisplayPreferenceController extends Controller
{
    private const MAX_BYTES = 16000;

    public function update(Request $request, string $key): JsonResponse
    {
        abort_unless(in_array($key, AdminDisplayPreference::KEYS, true), 404);

        $data = $request->validate(['value' => ['present', 'array']]);

        if (strlen((string) json_encode($data['value'])) > self::MAX_BYTES) {
            throw ValidationException::withMessages(['value' => 'The preference is too large.']);
        }

        AdminDisplayPreference::query()->updateOrCreate(
            ['admin_user_id' => $request->user()?->id, 'key' => $key],
            ['value' => $data['value']],
        );

        return response()->json(['data' => ['key' => $key]]);
    }
}
