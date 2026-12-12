<?php

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use Tests\TestCase;

class WebsiteCardPresentationTest extends TestCase
{
    public function test_engine_badge_uses_the_structured_displacement_independent_of_title(): void
    {
        $known = $this->card('card', [
            'engine_cc' => 110,
            'presentation' => ['title' => 'Scoopy'],
        ]);
        $this->assertSame('Scoopy', $known->evaluate('string(//h3)'));
        $this->assertSame('110cc', $known->evaluate('string(//*[@data-card-spec="engine_cc"]/dd)'));

        $unknown = $this->card('card', ['model' => 'Scoopy 110cc']);
        $this->assertSame('Scoopy 110cc', $unknown->evaluate('string(//h3)'));
        $this->assertSame(0.0, $unknown->evaluate('count(//*[@data-card-spec="engine_cc"])'));
        $this->assertSame('2026', $unknown->evaluate('string(//*[@data-card-spec="year"]/dd)'));
    }

    public function test_desktop_and_mini_cards_round_only_the_daily_thb_display(): void
    {
        $example = ['pricePreview' => [
            'day' => ['average_daily' => 216.67, 'currency' => 'THB', 'total_days' => 5],
            'month' => ['final_total' => 3900.25, 'currency' => 'THB'],
        ]];
        $quoted = [
            'availability' => ['status' => 'available'],
            'quote' => ['average_daily' => 233.33, 'final_total' => 700.25, 'currency' => 'THB', 'total_days' => 3],
        ];

        foreach (['card', 'mini-card'] as $partial) {
            $selector = $partial === 'card'
                ? '//div[contains(@class,"preview-rates")]//strong'
                : '//div[contains(@class,"mini-card-rates")]//strong';
            $exampleCard = $this->card($partial, $example);
            $quotedCard = $this->card($partial, $quoted);
            $this->assertStringContainsString('217', $exampleCard->evaluate("string(($selector)[1])"));
            $this->assertStringContainsString('3,900.25', $exampleCard->evaluate("string(($selector)[2])"));
            $this->assertStringContainsString('233', $quotedCard->evaluate("string(($selector)[1])"));
            $this->assertStringNotContainsString('233.33', $quotedCard->evaluate("string(($selector)[1])"));
            $this->assertStringContainsString('700.25', $quotedCard->evaluate("string(($selector)[2])"));
            $this->assertSame('Average per day', $quotedCard->evaluate('string(//*[@title="Average per day"]//*[@class="sr-only"])'));
        }
    }

    public function test_preview_caption_requires_actual_positive_days_and_is_hidden_for_selected_dates(): void
    {
        foreach (['card', 'mini-card'] as $partial) {
            $preview = ['day' => ['average_daily' => 250, 'currency' => 'THB'], 'month' => null];
            foreach ([null, 0, 7] as $days) {
                $preview['day']['total_days'] = $days;
                if ($days === null) {
                    unset($preview['day']['total_days']);
                }
                $card = $this->card($partial, ['pricePreview' => $preview]);
                $this->assertSame($days === 7 ? 1.0 : 0.0, $card->evaluate('count(//p[contains(@class,"price-basis")])'));
                if ($days === 7) {
                    $this->assertSame('Based on 7 rental days', $card->evaluate('string(//p[contains(@class,"price-basis")])'));
                }
            }
            $quoted = $this->card($partial, [
                'pricePreview' => $preview,
                'availability' => ['status' => 'available'],
                'quote' => ['average_daily' => 250, 'final_total' => 1250, 'currency' => 'THB', 'total_days' => 5],
            ]);
            $this->assertSame(0.0, $quoted->evaluate('count(//p[contains(@class,"price-basis")])'));
        }
    }

    public function test_desktop_artwork_uses_the_larger_published_variant_and_mini_artwork_is_responsive(): void
    {
        $artwork = ['presentation' => ['cover' => [
            'kind' => 'artwork',
            'alt' => 'Catalog artwork',
            'variants' => [
                'card' => ['url' => '/artwork/card.webp', 'width' => 480, 'height' => 401],
                'card_2x' => ['url' => '/artwork/card_2x.webp', 'width' => 960, 'height' => 803],
            ],
        ]]];
        $image = '//img[contains(@class,"website-cover-artwork")]';
        $desktop = $this->card('card', $artwork);
        $mini = $this->card('mini-card', $artwork);
        $this->assertSame('/artwork/card_2x.webp', $desktop->evaluate("string($image/@src)"));
        $this->assertSame('960', $desktop->evaluate("string($image/@width)"));
        $this->assertSame('/artwork/card.webp 480w, /artwork/card_2x.webp 960w', $mini->evaluate("string($image/@srcset)"));
        $this->assertSame('Catalog artwork', $mini->evaluate("string($image/@alt)"));
    }

    private function card(string $partial, array $vehicle): DOMXPath
    {
        $html = view('website.partials.'.$partial, [
            'vehicle' => array_replace([
                'id' => 1, 'type' => 'scooter', 'name' => 'Scoopy', 'model' => 'Scoopy', 'url' => '/en/vehicles/1-scoopy',
                'category' => null, 'primary_photo' => null, 'engine_cc' => null, 'year' => 2026, 'color' => null,
            ], $vehicle),
            't' => fn (string $key, array $replace = []) => __('website.'.$key, $replace, 'en'),
        ])->render();
        $document = new DOMDocument;
        $prior = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($prior);

        return new DOMXPath($document);
    }
}
