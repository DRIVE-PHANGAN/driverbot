<?php

namespace Tests\Feature;

use App\Domain\Website\Content\WebsiteDocumentService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class WebsiteSourcePresentationTest extends TestCase
{
    use RefreshDatabase;

    public function test_published_custom_blocks_keep_content_but_receive_shared_source_shell(): void
    {
        $this->withoutVite();
        Http::preventStrayRequests();
        Queue::fake();
        config(['website.enabled' => true, 'website.domain' => null, 'website.demo' => true,
            'website.preview.enabled' => false, 'website.cms.enabled' => true,
            'website.cms.admin_enabled' => true, 'website.accepting_requests' => false]);
        $admin = User::factory()->create();
        $documents = app(WebsiteDocumentService::class);
        foreach (['home', 'scooters', 'cars'] as $key) {
            $content = ['schema_version' => 1, 'title' => ['en' => 'Published custom '.$key], 'blocks' => [[
                'id' => (string) Str::uuid(), 'type' => 'hero', 'props' => [
                    'heading' => ['en' => 'Preserved custom '.$key], 'body' => ['en' => 'Preserved original CMS body'],
                    'image_ref' => 'island', 'action' => 'cars', 'action_label' => ['en' => 'Custom action'],
                ],
            ]]];
            $documents->savePageDraft($admin, $key, $content, 0);
            $documents->publishPage($admin, $key, 1);
            $this->get('/en'.($key === 'home' ? '' : '/'.$key))->assertOk()
                ->assertSee('source-page-'.$key, false)->assertSee('source-header-overlay', false)
                ->assertSee('Preserved custom '.$key)->assertSee('Preserved original CMS body')
                ->assertSee('/website/images/island.webp', false)->assertSee('Custom action')
                ->assertDontSee('original-'.$key.'-hero'.($key === 'home' ? '-optimized' : '').'.webp', false);
        }
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_cms_page_without_top_hero_keeps_header_in_flow(): void
    {
        $this->withoutVite();
        config(['website.enabled' => true, 'website.domain' => null, 'website.demo' => true,
            'website.preview.enabled' => false, 'website.cms.enabled' => true, 'website.cms.admin_enabled' => true]);
        $admin = User::factory()->create();
        $documents = app(WebsiteDocumentService::class);
        $documents->savePageDraft($admin, 'home', ['schema_version' => 1, 'title' => ['en' => 'No hero custom page'], 'blocks' => [[
            'id' => (string) Str::uuid(), 'type' => 'text_image', 'props' => [
                'heading' => ['en' => 'Custom text'], 'body' => ['en' => 'Preserved text'], 'image_ref' => 'island',
            ],
        ]]], 0);
        $documents->publishPage($admin, 'home', 1);
        $this->get('/en')->assertOk()->assertSee('source-page-home', false)
            ->assertDontSee('source-header-overlay', false)->assertSee('No hero custom page')->assertSee('Preserved text');
    }
}
