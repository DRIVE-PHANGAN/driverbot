<?php

use App\Domain\Website\VerifiedWebsiteReviews;
use App\Http\Controllers\Website\BookingOfferController;
use App\Http\Controllers\Website\CustomerAccountController;
use App\Http\Controllers\Website\CustomerNativeAuthController;
use App\Http\Controllers\Website\WebsiteController;
use App\Http\Controllers\Website\WebsiteDesignPreviewController;
use App\Http\Controllers\WebsiteAdmin\WebsiteMediaController;
use App\Http\Middleware\WebsiteAccess;
use Illuminate\Support\Facades\Route;

Route::middleware(WebsiteAccess::class)->name('website.')->group(function (): void {
    Route::get('website-media/{asset}/{variant}/{sha256}.webp', [WebsiteMediaController::class, 'published'])
        ->whereUuid('asset')->where('variant', 'card|card_2x|detail')->where('sha256', '[a-f0-9]{64}')->name('media');
    Route::get('sitemap.xml', [WebsiteController::class, 'sitemap'])->name('sitemap');
    Route::get('robots.txt', [WebsiteController::class, 'robots'])->name('robots');
    Route::prefix('{locale}')->where(['locale' => 'en|ru|uk'])->group(function (): void {
        Route::get('/design-preview', [WebsiteDesignPreviewController::class, 'start'])->middleware('throttle:30,1')->name('design-preview');
        Route::get('/design-preview/exit', [WebsiteDesignPreviewController::class, 'exit'])->name('design-preview.exit');
        Route::get('/account/login', [CustomerAccountController::class, 'login'])->name('customer.login');
        Route::middleware('throttle:customer-native-auth')->group(function (): void {
            Route::post('/account/email/request', [CustomerNativeAuthController::class, 'email'])->block(10, 10)->name('customer.email.request');
            Route::post('/account/email/login', [CustomerNativeAuthController::class, 'login'])->block(10, 10)->name('customer.email.login');
            Route::get('/account/email/token/{token}', [CustomerNativeAuthController::class, 'token'])->where('token', '[a-f0-9]{64}')->name('customer.email.token');
            Route::post('/account/email/token/{token}', [CustomerNativeAuthController::class, 'password'])->where('token', '[a-f0-9]{64}')->block(10, 10)->name('customer.email.password');
            Route::post('/account/telegram/start', [CustomerNativeAuthController::class, 'botBegin'])->block(10, 10)->name('customer.bot.start');
            Route::post('/account/telegram/link', [CustomerNativeAuthController::class, 'botBegin'])->block(10, 10)->name('customer.bot.link');
            Route::post('/account/telegram/consume', [CustomerNativeAuthController::class, 'botConsume'])->block(10, 10)->name('customer.bot.consume');
        });
        Route::get('/account/telegram/poll', [CustomerNativeAuthController::class, 'botPoll'])->middleware('throttle:customer-auth-poll')->name('customer.bot.poll');
        Route::get('/auth/{provider}', [CustomerAccountController::class, 'start'])->where('provider', 'google|telegram')->middleware('throttle:customer-auth')->block(10, 10)->name('customer.start');
        Route::get('/auth/{provider}/callback', [CustomerAccountController::class, 'callback'])->where('provider', 'google|telegram')->middleware('throttle:customer-auth')->block(10, 10)->name('customer.callback');
        Route::get('/account', [CustomerAccountController::class, 'show'])->name('customer.account');
        Route::post('/account/logout', [CustomerAccountController::class, 'logout'])->name('customer.logout');
        Route::post('/account/link/{provider}', [CustomerAccountController::class, 'link'])->where('provider', 'google|telegram')->middleware('throttle:customer-auth')->block(10, 10)->name('customer.link');
        Route::post('/account/claim/{reference}', [CustomerAccountController::class, 'claim'])->whereUuid('reference')->middleware('throttle:customer-auth')->block(10, 10)->name('customer.claim');
        Route::post('/account/sessions/revoke', [CustomerAccountController::class, 'revoke'])->middleware('throttle:customer-auth')->name('customer.revoke');
        Route::get('/', [WebsiteController::class, 'home'])->name('home');
        Route::post('/reviews/permit', [VerifiedWebsiteReviews::class, 'permit'])->name('reviews.permit');
        Route::get('/how-it-works', [WebsiteController::class, 'howItWorks'])->name('how-it-works');
        Route::get('/island-guide', [WebsiteController::class, 'islandGuide'])->name('island-guide');
        Route::get('/{catalog}', [WebsiteController::class, 'catalog'])->where('catalog', 'cars|scooters')->name('catalog');
        Route::get('/vehicles/{vehicle}/quote', [WebsiteController::class, 'quote'])->whereNumber('vehicle')->middleware('throttle:website-read')->name('quote');
        Route::get('/vehicles/{vehicle}/availability', [WebsiteController::class, 'availability'])->whereNumber('vehicle')->middleware('throttle:website-read')->name('availability');
        Route::get('/vehicles/{slug}', [WebsiteController::class, 'vehicle'])->where('slug', '[0-9]+-.+')->name('vehicle');
        Route::get('/book/{vehicle}', [WebsiteController::class, 'booking'])->whereNumber('vehicle')->name('booking');
        Route::post('/book/{vehicle}', [WebsiteController::class, 'store'])->whereNumber('vehicle')->middleware('throttle:website-submit')->block(10, 10)->name('booking.store');
        Route::get('/offer/{token}', [BookingOfferController::class, 'show'])->where('token', '[a-f0-9]{64}')->middleware('throttle:website-read')->name('offer');
        Route::post('/offer/{token}', [BookingOfferController::class, 'confirm'])->where('token', '[a-f0-9]{64}')->middleware('throttle:website-submit')->block(10, 10)->name('offer.confirm');
        Route::get('/requests/{reference}', [WebsiteController::class, 'status'])->whereUuid('reference')->name('status');
        Route::post('/requests/{reference}/cancel', [WebsiteController::class, 'cancel'])->whereUuid('reference')->middleware('throttle:website-submit')->block(10, 10)->name('booking.cancel');
        Route::get('/policies/{policy}', [WebsiteController::class, 'policy'])->where('policy', 'terms|privacy|contact')->name('policy');
        Route::post('/policies/contact/prepare', [WebsiteController::class, 'prepareContact'])->middleware('throttle:website-submit')->name('contact.prepare');
    });
});
