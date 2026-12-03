<?php

return [
    // An ID alone never enables collection. No credentials belong in this file.
    'enabled' => (bool) env('WEBSITE_ANALYTICS_ENABLED', false),
    'measurement_id' => env('WEBSITE_ANALYTICS_MEASUREMENT_ID'),
    // Owner verifies Enhanced Measurement, destinations and user-provided data.
    'stream_reviewed' => (bool) env('WEBSITE_ANALYTICS_STREAM_REVIEWED', false),
];
