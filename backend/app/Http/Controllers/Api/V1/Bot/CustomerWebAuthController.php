<?php

namespace App\Http\Controllers\Api\V1\Bot;

use App\Domain\CustomerAuth\Services\CustomerBotLogin;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerWebAuthController extends Controller
{
    public function inspect(Request $request, CustomerBotLogin $bot): JsonResponse
    {
        $data = $this->validated($request);

        return response()->json(['data' => $bot->attest($data['challenge'], $data['telegram_id'])]);
    }

    public function confirm(Request $request, CustomerBotLogin $bot): JsonResponse
    {
        $data = $this->validated($request, true);

        return response()->json(['data' => $bot->attest($data['challenge'], $data['telegram_id'], $data['confirmation_code'])]);
    }

    /** @return ($confirm is true ? array{challenge: string, telegram_id: string, confirmation_code: string} : array{challenge: string, telegram_id: string}) */
    private function validated(Request $request, bool $confirm = false): array
    {
        return $request->validate(['challenge' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{43}$/D'],
            'telegram_id' => ['required', 'string', 'regex:/^[1-9][0-9]{0,19}$/D'],
            ...($confirm ? ['confirmation_code' => ['required', 'string', 'regex:/^[A-F0-9]{6}$/D']] : [])]);
    }
}
