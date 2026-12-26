<?php

use App\Domain\Website\WebsiteImages;
use App\Http\Controllers\Auth\PinLoginController;
use App\Http\Controllers\Settings\AppearanceController;
use App\Http\Controllers\Settings\BotTextsController;
use App\Http\Controllers\Settings\PinController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Settings\TelegramController;
use App\Http\Controllers\Settings\TimelineColorsController;
use App\Http\Controllers\Settings\WebsiteDesignController;
use App\Http\Controllers\Settings\WebsiteImagesController;
/* @chisel-password-confirmation */
use App\Http\Middleware\RequireAdminCapability;
/* @end-chisel-password-confirmation */
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

Route::post('login/pin', [PinLoginController::class, 'store'])
    ->middleware(['guest', 'throttle:admin-pin'])
    ->name('login.pin');

Route::middleware(['auth', 'admin.active', RequireAdminCapability::class])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
});

Route::middleware(['auth', 'admin.active', 'verified', RequireAdminCapability::class])->group(function () {
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        /* @chisel-password-confirmation */
        ->middleware(RequirePassword::class)
        /* @end-chisel-password-confirmation */
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::get('settings/appearance', [AppearanceController::class, 'edit'])->name('appearance.edit');

    Route::get('settings/bot-texts', [BotTextsController::class, 'edit'])->name('bot-texts.edit');
    Route::patch('settings/bot-texts/draft', [BotTextsController::class, 'draft'])->name('bot-texts.draft');
    Route::post('settings/bot-texts/publish', [BotTextsController::class, 'publish'])->name('bot-texts.publish');

    Route::get('settings/timeline-colors', [TimelineColorsController::class, 'edit'])->name('timeline-colors.edit');
    Route::patch('settings/timeline-colors', [TimelineColorsController::class, 'update'])->name('timeline-colors.update');

    Route::get('settings/website-design', [WebsiteDesignController::class, 'edit'])->name('website-design.edit');
    Route::get('settings/website-design/preview-exit', [WebsiteDesignController::class, 'exitPreview'])->name('website-design.preview-exit');
    Route::patch('settings/website-design', [WebsiteDesignController::class, 'update'])->name('website-design.update');
    Route::post('settings/website-design/presets', [WebsiteDesignController::class, 'storePreset'])->middleware('throttle:20,1')->name('website-design.presets.store');
    Route::delete('settings/website-design/presets/{preset}', [WebsiteDesignController::class, 'destroyPreset'])->whereNumber('preset')->name('website-design.presets.destroy');
    Route::post('settings/website-design/images/{slot}', [WebsiteImagesController::class, 'store'])->whereIn('slot', array_keys(WebsiteImages::SLOTS))->middleware('throttle:20,1')->name('website-design.images.store');
    Route::delete('settings/website-design/images/{slot}', [WebsiteImagesController::class, 'destroy'])->whereIn('slot', array_keys(WebsiteImages::SLOTS))->name('website-design.images.destroy');
    Route::patch('settings/website-design/footer-images', [WebsiteImagesController::class, 'footer'])->name('website-design.images.footer');
    Route::get('settings/website-design/images/{slot}/{variant}/{sha256}.webp', [WebsiteImagesController::class, 'show'])->whereIn('slot', array_keys(WebsiteImages::SLOTS))->whereIn('variant', ['detail', 'card'])->where('sha256', '[a-f0-9]{64}')->name('website-design.images.show');

    Route::middleware(RequirePassword::class)->group(function (): void {
        Route::post('settings/pin', [PinController::class, 'store'])
            ->middleware('throttle:6,1')
            ->name('admin-pin.store');
        Route::delete('settings/trusted-devices/{device}', [PinController::class, 'destroy'])
            ->whereNumber('device')
            ->name('trusted-devices.destroy');
        Route::delete('settings/trusted-devices', [PinController::class, 'destroyAll'])
            ->name('trusted-devices.destroy-all');
        Route::get('settings/telegram', [TelegramController::class, 'edit'])
            ->name('telegram.edit');
        Route::post('settings/telegram/binding-code', [TelegramController::class, 'issueCode'])
            ->middleware('throttle:5,1')
            ->name('telegram.binding-code.store');
        Route::post('settings/telegram/test', [TelegramController::class, 'test'])
            ->middleware('throttle:3,1')
            ->name('telegram.test');
        Route::delete('settings/telegram/binding', [TelegramController::class, 'destroy'])
            ->middleware('throttle:5,1')
            ->name('telegram.binding.destroy');
    });
});

/* @chisel-passkeys */
Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
/* @end-chisel-passkeys */
