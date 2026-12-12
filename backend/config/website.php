<?php

$demo = (bool) env('WEBSITE_DEMO', false);
$demoPolicies = $demo ? array_fill_keys(['en', 'ru', 'uk'], 'DEMO ONLY. Preview catalog, sample availability and test requests; no live rental, payment or customer contact takes place. These demonstration terms are not production legal terms.') : [];

return [
    'enabled' => (bool) env('WEBSITE_ENABLED', false),
    'domain' => env('WEBSITE_DOMAIN'),
    'url' => env('WEBSITE_URL'),
    'name' => 'Drive Phangan',
    'demo' => $demo,
    // Visitors keep the classic look until WEBSITE_DESIGN=v2. Admins can see the new design
    // first through the hidden preview link on the admin "Website design" page.
    'design' => env('WEBSITE_DESIGN') === 'v2' ? 'v2' : 'classic',
    'block_outbound' => (bool) env('WEBSITE_BLOCK_OUTBOUND', false),
    'indexable' => (bool) env('WEBSITE_INDEXABLE', false),
    'accepting_requests' => (bool) env('WEBSITE_ACCEPTING_REQUESTS', false),
    'policy_mode' => env('WEBSITE_POLICY_MODE', 'terms-and-privacy'),
    'rental_terms_release' => env('WEBSITE_RENTAL_TERMS_RELEASE'),
    'terms_version' => env('WEBSITE_TERMS_VERSION', $demo ? 'DEMO-2026-10-31' : null),
    'locales' => ['en', 'ru', 'uk'],
    'contacts' => [
        'telegram' => env('WEBSITE_TELEGRAM_URL'),
        'whatsapp' => env('WEBSITE_WHATSAPP_URL'),
        'email' => env('WEBSITE_EMAIL_URL'),
        'maps' => env('WEBSITE_MAPS_URL'),
    ],
    'business' => [
        'legal_name' => env('WEBSITE_LEGAL_NAME'),
        'address' => env('WEBSITE_ADDRESS'),
        'telephone' => env('WEBSITE_TELEPHONE'),
    ],
    'policies' => ['terms' => $demoPolicies, 'privacy' => $demoPolicies, 'contact' => []],
    // Add only operator-verified source/timestamp/statistics and localized quotes.
    // No source-design sample rating, review count or quote is a production fact.
    'verified_reviews' => null,
    // Public browser credential only; restrict it to the website origins and
    // Maps JavaScript API / Places UI Kit in Google Cloud.
    'places_reviews' => [
        // Strict enum: null keeps the preview-based default; invalid values deny permits.
        'budget_scope' => env('WEBSITE_REVIEWS_BUDGET_SCOPE'),
        'cards_enabled' => (bool) env('WEBSITE_PLACES_REVIEW_CARDS_ENABLED', false),
        'enabled' => (bool) env('WEBSITE_PLACES_REVIEWS_ENABLED', false),
        'browser_key' => env('WEBSITE_PLACES_BROWSER_KEY'),
        'place_id' => env('WEBSITE_PLACES_PLACE_ID'),
    ],
    // Business profile source approved from the supplied design; no rating or
    // review-count claim is inferred from the existence of this link.
    'review_source_url' => 'https://www.google.com/maps/place/DRIVE+PHANGAN/@9.7015584,100.0287636,1339m/data=!3m1!1e3!4m8!3m7!1s0x3054fdae5484bbb9:0x4b27e795c07b8811!8m2!3d9.702293!4d100.0309125!9m1!1b1!16s%2Fg%2F11hf5t6yj9',
    'cms' => [
        'admin_enabled' => (bool) env('WEBSITE_CMS_ADMIN_ENABLED', false),
        'policy_publishing_enabled' => (bool) env('WEBSITE_CMS_POLICY_PUBLISHING_ENABLED', false),
        'enabled' => (bool) env('WEBSITE_CMS_ENABLED', false),
        'static_assets' => [
            'home_hero' => '/website/images/home-hero.webp',
            'cars' => '/website/images/cars.webp',
            'scooters' => '/website/images/scooters.webp',
            'island' => '/website/images/island.webp',
            'robot_phone' => '/website/images/robot-phone.webp',
            'robot_standing' => '/website/images/robot-standing.webp',
            'robot_wheel' => '/website/images/robot-wheel.webp',
        ],
        'media' => [
            'max_bytes' => 6 * 1024 * 1024,
            'max_pixels' => 6_000_000,
            'max_dimension' => 4096,
            'max_variant_bytes' => 2 * 1024 * 1024,
            'memory_budget_bytes' => 128 * 1024 * 1024,
        ],
    ],
    'preview' => [
        'enabled' => (bool) env('WEBSITE_PREVIEW_MODE', false),
        // Intentionally not cast: unknown strings must fail the runtime guard.
        'public_access' => env('WEBSITE_PREVIEW_PUBLIC_ACCESS', false),
        // Strict opt-in; only the fixed isolated admin hostname and pinned actors.
        'admin_enabled' => env('WEBSITE_PREVIEW_ADMIN_ENABLED', false),
        'admin_host' => env('WEBSITE_PREVIEW_ADMIN_HOST'),
        'admin_actor_ids' => [
            'full_admin' => env('WEBSITE_PREVIEW_FULL_ADMIN_ID'),
            'booking_reviewer' => env('WEBSITE_PREVIEW_REVIEWER_ID'),
        ],
        'host' => env('WEBSITE_PREVIEW_HOST'),
        'snapshot_sha256' => env('WEBSITE_PREVIEW_SNAPSHOT_SHA256'),
        'pricing_source_sha256' => env('WEBSITE_PREVIEW_PRICING_SHA256'),
        'mapping_sha256' => env('WEBSITE_PREVIEW_MAPPING_SHA256'),
        'media_manifest_sha256' => env('WEBSITE_PREVIEW_MEDIA_SHA256'),
        'instance_id' => env('WEBSITE_PREVIEW_INSTANCE_ID'),
        'auth_user' => env('WEBSITE_PREVIEW_AUTH_USER'),
    ],
];
