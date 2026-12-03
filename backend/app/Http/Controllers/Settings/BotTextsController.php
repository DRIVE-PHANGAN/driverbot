<?php

namespace App\Http\Controllers\Settings;

use App\Domain\Integrations\Bot\Services\BotTextContent;
use App\Http\Controllers\Concerns\HandlesAdminContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateBotTextsRequest;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class BotTextsController extends Controller
{
    use HandlesAdminContext;

    public function edit(BotTextContent $content): Response
    {
        $settings = $content->settings();

        return Inertia::render('bot-content/Edit', [
            'revision' => $settings->revision,
            'draft' => (object) $settings->draft_content,
            'published' => (object) $settings->published_content,
            'defaults' => $content->defaults(),
            'locales' => BotTextContent::LOCALES,
            'messageKeys' => BotTextContent::KEYS,
            'greetings' => BotTextContent::GREETINGS,
            'textLimit' => BotTextContent::TEXT_LIMIT,
            'nameLimit' => BotTextContent::NAME_LIMIT,
            'actions' => [
                'draft' => route('bot-texts.draft', absolute: false),
                'publish' => route('bot-texts.publish', absolute: false),
            ],
        ]);
    }

    public function draft(UpdateBotTextsRequest $request, BotTextContent $content): RedirectResponse
    {
        $content->saveDraft($this->admin($request), (int) $request->validated('expected_revision'), $request->validated('messages'));

        return to_route('bot-texts.edit', [], 303);
    }

    public function publish(UpdateBotTextsRequest $request, BotTextContent $content): RedirectResponse
    {
        $content->publish($this->admin($request), (int) $request->validated('expected_revision'));

        return to_route('bot-texts.edit', [], 303);
    }
}
