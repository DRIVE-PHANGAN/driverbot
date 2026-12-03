<?php

namespace App\Http\Controllers\Api\V1\Bot;

use App\Domain\Bookings\Services\CustomerRentalPolicy;
use App\Domain\Integrations\Bot\Services\BotTextContent;
use App\Http\Controllers\Controller;
use App\Http\Responses\BotApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConfigurationController extends Controller
{
    public function __invoke(Request $request, BotTextContent $texts): JsonResponse
    {
        $published = $texts->settings()->published_content;

        return BotApiResponse::success($request, [
            'timezone' => (string) config('business.timezone'),
            'currency' => (string) config('business.currency'),
            'terms_version' => $texts->termsVersion($published),
            'pending_ttl_hours' => (int) config('business.pending_ttl_hours'),
            'manager_telegram' => config('business.manager_telegram'),
            'earliest_start_date' => CustomerRentalPolicy::earliest()->toDateString(),
            'minimum_rental_days' => app(CustomerRentalPolicy::class)->minimumDays(),
            'bot_texts' => (object) $published,
        ]);
    }
}
