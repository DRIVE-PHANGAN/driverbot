<?php

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use App\Http\Controllers\Bookings\BookingAdminNoteController;
use App\Http\Controllers\Bookings\BookingController;
use App\Http\Controllers\Bookings\BookingCsvExportController;
use App\Http\Controllers\Bookings\BookingDatesController;
use App\Http\Controllers\Bookings\BookingDetailsController;
use App\Http\Controllers\Bookings\BookingExtensionController;
use App\Http\Controllers\Bookings\BookingGroupController;
use App\Http\Controllers\Bookings\BookingOfferLinkController;
use App\Http\Controllers\Bookings\BookingPriceOverrideController;
use App\Http\Controllers\Bookings\BookingPriceRecalculationController;
use App\Http\Controllers\Bookings\BookingQuoteController;
use App\Http\Controllers\Bookings\BookingStatusController;
use App\Http\Controllers\Bookings\BookingVehicleController;
use App\Http\Controllers\Bookings\CustomerLookupController;
use App\Http\Controllers\Customers\CustomerController;
use App\Http\Controllers\Customers\CustomerDocumentController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Finance\FinanceDashboardController;
use App\Http\Controllers\Finance\FinanceEntryController;
use App\Http\Controllers\Finance\FinanceRecurringController;
use App\Http\Controllers\Finance\FinanceSettingsController;
use App\Http\Controllers\Finance\FinanceYearSheetController;
use App\Http\Controllers\Finance\VehicleFinanceController;
use App\Http\Controllers\PricingPresets\PricingPresetController;
use App\Http\Controllers\PricingPresets\PricingSeasonCalendarController;
use App\Http\Controllers\PricingPresets\PricingToolsController;
use App\Http\Controllers\Settings\DisplayPreferenceController;
use App\Http\Controllers\TimelineController;
use App\Http\Controllers\TimelineMaintenanceController;
use App\Http\Controllers\Vehicles\CategoryController;
use App\Http\Controllers\Vehicles\FleetOrderController;
use App\Http\Controllers\Vehicles\RentalPolicyController;
use App\Http\Controllers\Vehicles\VehicleController;
use App\Http\Controllers\Vehicles\VehicleIconController;
use App\Http\Controllers\Vehicles\VehicleLifecycleController;
use App\Http\Controllers\Vehicles\VehiclePhotoController;
use App\Http\Controllers\Vehicles\VehiclePricingController;
use App\Http\Controllers\Vehicles\VehiclePricingPresetController;
use App\Http\Middleware\RequireAdminCapability;
use App\Http\Middleware\RequireFinancePassword;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', function (Request $request) {
    $authorizer = app(AdminCapabilityAuthorizer::class);

    return redirect($authorizer->allows($request->user()?->id, 'review_bookings')
        && ! $authorizer->allows($request->user()?->id, 'manage') ? '/bookings' : '/dashboard');
})->name('home');

Route::middleware(['auth', 'admin.active', 'verified', RequireAdminCapability::class])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    // Finance checks the view_finance right first (RequireAdminCapability), then asks for the password again.
    Route::middleware(RequireFinancePassword::class)->group(function (): void {
        Route::get('finance', FinanceDashboardController::class)->name('finance.index');
        Route::get('finance/year', FinanceYearSheetController::class)->name('finance.year');
        Route::put('finance/vehicles/{vehicle}/purchase', [VehicleFinanceController::class, 'updatePurchase'])->name('finance.vehicles.purchase');
        Route::post('finance/vehicles/{vehicle}/service-records', [VehicleFinanceController::class, 'storeServiceRecord'])->name('finance.service-records.store');
        Route::get('finance/settings', [FinanceSettingsController::class, 'index'])->name('finance.settings');
        Route::post('finance/groups', [FinanceSettingsController::class, 'storeGroup'])->name('finance.groups.store');
        Route::put('finance/groups/{group}', [FinanceSettingsController::class, 'updateGroup'])->name('finance.groups.update');
        Route::delete('finance/groups/{group}', [FinanceSettingsController::class, 'destroyGroup'])->name('finance.groups.destroy');
        Route::post('finance/rows', [FinanceSettingsController::class, 'storeRow'])->name('finance.rows.store');
        Route::put('finance/rows/{asset}', [FinanceSettingsController::class, 'updateRow'])->name('finance.rows.update');
        Route::post('finance/rows/{asset}/move', [FinanceSettingsController::class, 'moveRow'])->name('finance.rows.move');
        Route::delete('finance/rows/{asset}', [FinanceSettingsController::class, 'destroyRow'])->name('finance.rows.destroy');
        Route::post('finance/rows/{asset}/entries', [FinanceEntryController::class, 'store'])->name('finance.entries.store');
        Route::put('finance/entries/{entry}', [FinanceEntryController::class, 'update'])->name('finance.entries.update');
        Route::delete('finance/entries/{entry}', [FinanceEntryController::class, 'destroy'])->name('finance.entries.destroy');
        Route::post('finance/recurring', [FinanceRecurringController::class, 'store'])->name('finance.recurring.store');
        Route::put('finance/recurring/{plan}', [FinanceRecurringController::class, 'update'])->name('finance.recurring.update');
        Route::delete('finance/recurring/{plan}', [FinanceRecurringController::class, 'destroy'])->name('finance.recurring.destroy');
    });
    Route::put('display-preferences/{key}', [DisplayPreferenceController::class, 'update'])->name('display-preferences.update');
    Route::get('timeline', TimelineController::class)->name('timeline.index');
    Route::post('timeline/maintenance', [TimelineMaintenanceController::class, 'store'])->name('timeline.maintenance.store');
    Route::delete('timeline/maintenance/{occupancy}', [TimelineMaintenanceController::class, 'destroy'])->name('timeline.maintenance.destroy');

    Route::get('pricing-presets', [PricingPresetController::class, 'index'])->name('pricing-presets.index');
    Route::post('pricing-presets/draft-preview', [PricingToolsController::class, 'previewDraft'])->name('pricing-presets.draft-preview');
    Route::get('pricing-presets/season-calendar', [PricingSeasonCalendarController::class, 'show'])->name('pricing-presets.season-calendar.show');
    Route::post('pricing-presets/season-calendar/preview', [PricingSeasonCalendarController::class, 'preview'])->name('pricing-presets.season-calendar.preview');
    Route::put('pricing-presets/season-calendar', [PricingSeasonCalendarController::class, 'update'])->name('pricing-presets.season-calendar.update');
    Route::get('pricing-presets/fleet', [PricingToolsController::class, 'fleet'])->name('pricing-presets.fleet');
    Route::get('pricing-presets/export', [PricingToolsController::class, 'export'])->name('pricing-presets.export');
    Route::post('pricing-presets/import-preview', [PricingToolsController::class, 'preview'])->name('pricing-presets.import-preview');
    Route::post('pricing-presets/import-commit', [PricingToolsController::class, 'commit'])->name('pricing-presets.import-commit');
    Route::post('pricing-presets/assignments', [PricingToolsController::class, 'assign'])->name('pricing-presets.assignments');
    Route::patch('pricing-presets/bulk', [PricingToolsController::class, 'bulkUpdate'])->name('pricing-presets.bulk');
    Route::post('pricing-presets/reorder', [PricingToolsController::class, 'reorder'])->name('pricing-presets.reorder');
    Route::delete('pricing-presets/{pricingPreset}', [PricingToolsController::class, 'destroy'])->name('pricing-presets.destroy');
    Route::get('pricing-presets/{pricingPreset}/calculate', [PricingToolsController::class, 'calculate'])->name('pricing-presets.calculate');
    Route::post('pricing-presets', [PricingPresetController::class, 'store'])->name('pricing-presets.store');
    Route::post('pricing-presets/{pricingPreset}/copy', [PricingPresetController::class, 'copy'])->name('pricing-presets.copy');
    Route::patch('pricing-presets/{pricingPreset}', [PricingPresetController::class, 'update'])->name('pricing-presets.update');

    Route::get('vehicles', [VehicleController::class, 'index'])->name('vehicles.index');
    Route::patch('bookings/{booking}/details', [BookingDetailsController::class, 'update'])->name('bookings.details.update');
    Route::get('vehicles/create', [VehicleController::class, 'create'])->name('vehicles.create');
    Route::post('vehicles', [VehicleController::class, 'store'])->name('vehicles.store');
    Route::patch('vehicles/order', FleetOrderController::class)->name('vehicles.order');
    Route::patch('vehicles/{vehicle}/quick', [VehicleController::class, 'quickUpdate'])->name('vehicles.quick-update');
    Route::get('vehicles/{vehicle}/edit', [VehicleController::class, 'edit'])->name('vehicles.edit');
    Route::patch('vehicles/{vehicle}', [VehicleController::class, 'update'])->name('vehicles.update');
    Route::post('vehicles/{vehicle}/archive', [VehicleLifecycleController::class, 'archive'])->name('vehicles.archive');
    Route::post('vehicles/{vehicle}/restore', [VehicleLifecycleController::class, 'restore'])->name('vehicles.restore');
    Route::post('vehicles/{vehicle}/unpublish', [VehicleLifecycleController::class, 'unpublish'])->name('vehicles.unpublish');
    Route::delete('vehicles/{vehicle}', [VehicleLifecycleController::class, 'destroy'])->name('vehicles.destroy');
    Route::post('vehicles/{vehicle}/photos', [VehiclePhotoController::class, 'store'])->name('vehicles.photos.store');
    Route::patch('vehicles/{vehicle}/photos', [VehiclePhotoController::class, 'arrange'])->name('vehicles.photos.arrange');
    Route::delete('vehicles/{vehicle}/photos/{photo}', [VehiclePhotoController::class, 'destroy'])->name('vehicles.photos.destroy');
    Route::post('vehicles/{vehicle}/icon', [VehicleIconController::class, 'store'])->name('vehicles.icon.store');
    Route::delete('vehicles/{vehicle}/icon', [VehicleIconController::class, 'destroy'])->name('vehicles.icon.destroy');
    Route::patch('vehicles/{vehicle}/pricing', [VehiclePricingController::class, 'update'])->name('vehicles.pricing.update');
    Route::get('vehicles/{vehicle}/pricing', [VehiclePricingController::class, 'show'])->name('vehicles.pricing.show');
    Route::get('vehicles/{vehicle}/pricing/generate', [VehiclePricingController::class, 'generate'])->name('vehicles.pricing.generate');
    Route::get('vehicles/{vehicle}/pricing/quote', [VehiclePricingController::class, 'quote'])->name('vehicles.pricing.quote');
    Route::put('vehicles/{vehicle}/pricing-preset', [VehiclePricingPresetController::class, 'attach'])->name('vehicles.pricing-preset.attach');
    Route::delete('vehicles/{vehicle}/pricing-preset', [VehiclePricingPresetController::class, 'detach'])->name('vehicles.pricing-preset.detach');

    Route::get('categories', [CategoryController::class, 'index'])->name('categories.index');
    Route::put('categories/rental-policy', RentalPolicyController::class)->name('categories.rental-policy');
    Route::post('categories', [CategoryController::class, 'store'])->name('categories.store');
    Route::patch('categories/{category}', [CategoryController::class, 'update'])->name('categories.update');

    Route::get('customers', [CustomerController::class, 'index'])->name('customers.index');
    Route::get('customers/{customer}', [CustomerController::class, 'show'])->name('customers.show');
    Route::post('customers/{customer}/documents', [CustomerDocumentController::class, 'storeForCustomer'])->name('customers.documents.store');
    Route::post('bookings/{booking}/documents', [CustomerDocumentController::class, 'storeForBooking'])->name('bookings.documents.store');
    Route::get('documents/{document}', [CustomerDocumentController::class, 'download'])->name('documents.download');
    Route::delete('documents/{document}', [CustomerDocumentController::class, 'destroy'])->name('documents.destroy');

    Route::get('bookings/quote', [BookingQuoteController::class, 'create'])->name('bookings.quote');
    Route::get('bookings/customers/search', CustomerLookupController::class)->name('bookings.customers.search');
    Route::get('bookings/export.csv', BookingCsvExportController::class)->name('bookings.export');
    Route::get('bookings', [BookingController::class, 'index'])->name('bookings.index');
    Route::get('bookings/create', [BookingController::class, 'create'])->name('bookings.create');
    Route::post('bookings', [BookingController::class, 'store'])->name('bookings.store');
    Route::get('bookings/{booking}', [BookingController::class, 'show'])->name('bookings.show');
    Route::get('bookings/{booking}/quote', [BookingQuoteController::class, 'booking'])->name('bookings.booking-quote');
    Route::get('bookings/{booking}/extension-quote', [BookingExtensionController::class, 'quote'])->name('bookings.extension-quote');
    Route::post('bookings/{booking}/extensions', [BookingExtensionController::class, 'store'])->name('bookings.extensions.store');
    Route::patch('bookings/{booking}/dates', [BookingDatesController::class, 'update'])->name('bookings.dates.update');
    Route::get('bookings/{booking}/vehicle-options', [BookingVehicleController::class, 'options'])->name('bookings.vehicle-options');
    Route::patch('bookings/{booking}/vehicle', [BookingVehicleController::class, 'update'])->name('bookings.vehicle.update');
    Route::post('bookings/{booking}/reoffer', [BookingVehicleController::class, 'reoffer'])->name('bookings.reoffer');
    Route::get('bookings/{booking}/swap-options', [BookingVehicleController::class, 'swapOptions'])->name('bookings.swap-options');
    Route::post('bookings/{booking}/swap', [BookingVehicleController::class, 'swap'])->name('bookings.swap');
    Route::patch('bookings/{booking}/admin-note', [BookingAdminNoteController::class, 'update'])->name('bookings.admin-note.update');
    Route::post('bookings/{booking}/price-recalculations', [BookingPriceRecalculationController::class, 'store'])->name('bookings.price-recalculations.store');
    Route::post('bookings/{booking}/price-overrides', [BookingPriceOverrideController::class, 'store'])->name('bookings.price-overrides.store');
    Route::post('bookings/{booking}/approve', [BookingStatusController::class, 'approve'])->name('bookings.approve');
    Route::post('bookings/{booking}/group-vehicles', [BookingGroupController::class, 'store'])->name('bookings.group-vehicles.store');
    Route::post('bookings/{booking}/group-approve', [BookingGroupController::class, 'approve'])->name('bookings.group-approve');
    Route::post('bookings/{booking}/offer-link', [BookingOfferLinkController::class, 'store'])->middleware('throttle:30,1')->name('bookings.offer-link.store');
    Route::post('bookings/{booking}/reject', [BookingStatusController::class, 'reject'])->name('bookings.reject');
    Route::post('bookings/{booking}/activate', [BookingStatusController::class, 'activate'])->name('bookings.activate');
    Route::post('bookings/{booking}/complete', [BookingStatusController::class, 'complete'])->name('bookings.complete');
    Route::post('bookings/{booking}/restore-completion', [BookingStatusController::class, 'restoreCompletion'])->name('bookings.restore-completion');
    Route::post('bookings/{booking}/cancel', [BookingStatusController::class, 'cancel'])->name('bookings.cancel');
    Route::post('bookings/{booking}/no-show', [BookingStatusController::class, 'noShow'])->name('bookings.no-show');
});

require __DIR__.'/settings.php';
require __DIR__.'/website.php';
require __DIR__.'/website-admin.php';
