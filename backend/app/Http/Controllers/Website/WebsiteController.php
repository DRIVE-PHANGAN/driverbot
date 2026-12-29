<?php

namespace App\Http\Controllers\Website;

use App\Domain\Availability\Services\BookingAvailabilityService;
use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Bookings\Services\BookingSwapChain;
use App\Domain\Bookings\Services\CustomerCancellationPolicy;
use App\Domain\Bookings\Services\CustomerRentalPolicy;
use App\Domain\CustomerAuth\Exceptions\CustomerAuthException;
use App\Domain\CustomerAuth\Services\CustomerAuthReturn;
use App\Domain\CustomerAuth\Services\CustomerBookingAccess;
use App\Domain\CustomerAuth\Services\CustomerBotLogin;
use App\Domain\CustomerAuth\Services\CustomerEmailAuth;
use App\Domain\CustomerAuth\Services\CustomerIdentityService;
use App\Domain\CustomerAuth\Services\OidcProviderCatalog;
use App\Domain\Customers\Services\PhoneNumberService;
use App\Domain\Pricing\Exceptions\PricingException;
use App\Domain\Pricing\ValueObjects\RentalPeriod;
use App\Domain\Vehicles\Services\VehiclePhotoVariants;
use App\Domain\Website\Content\WebsitePageAssembler;
use App\Domain\Website\GuestBookingService;
use App\Domain\Website\PublicAvailability;
use App\Domain\Website\PublicCatalog;
use App\Domain\Website\PublicCatalogPriceFilter;
use App\Domain\Website\VerifiedWebsiteReviews;
use App\Domain\Website\WebsiteBookingOwnership;
use App\Domain\Website\WebsiteContactDraft;
use App\Domain\Website\WebsiteImages;
use App\Domain\Website\WebsitePickupDate;
use App\Domain\Website\WebsitePolicies;
use App\Domain\Website\WebsiteSettings;
use App\Domain\Website\WebsiteValidation;
use App\Http\Controllers\Controller;
use App\Http\Requests\Website\PrepareWebsiteContactRequest;
use App\Http\Requests\Website\StoreGuestBookingRequest;
use App\Models\Booking;
use App\Models\Category;
use App\Models\CustomerAccount;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WebsiteController extends Controller
{
    public function __construct(private readonly PublicCatalog $catalog) {}

    public function home(Request $request, string $locale): Response
    {
        $vehicles = $this->catalog->query()->orderBy('sort_order')->orderBy('id')->limit(6)->get()
            ->map(fn ($vehicle) => $this->catalog->present($vehicle, $locale))->all();

        return $this->page($request, 'home', compact('vehicles'));
    }

    public function howItWorks(Request $request, string $locale): Response
    {
        return $this->page($request, 'how-it-works', []);
    }

    public function islandGuide(Request $request, string $locale): Response
    {
        $guideCategories = array_map(fn (array $category): array => [...$category,
            'url' => route('website.catalog', ['locale' => $locale, 'catalog' => 'scooters', 'category_id' => $category['id']])],
            $this->categoryOptions($this->catalog->query()->where('type', 'scooter')));

        return $this->page($request, 'island-guide', compact('guideCategories'));
    }

    public function catalog(Request $request, string $locale, string $catalog): Response
    {
        $base = $this->catalog->query()->where('type', $catalog === 'cars' ? 'car' : 'scooter');
        $categoryOptions = $this->categoryOptions($base);
        $filters = $request->validate([
            ...$this->dateRules(false),
            'q' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'brand' => ['nullable', 'string', 'max:100'], 'model' => ['nullable', 'string', 'max:100'],
            'color' => ['nullable', 'string', 'max:100'], 'engine_cc' => ['nullable', 'integer', 'between:1,10000'],
            'year' => ['nullable', 'integer', 'between:1900,2200'], 'seats' => ['nullable', 'integer', 'between:1,100'],
            'abs' => ['nullable', 'boolean'], 'transmission' => ['nullable', Rule::in(['automatic', 'manual', 'semi_automatic'])],
            'category_id' => ['nullable', 'integer', 'min:1', Rule::in(array_column($categoryOptions, 'id'))],
            'only_available' => ['nullable', 'boolean'],
            'price_min' => ['bail', 'nullable', 'string', 'regex:/\A[0-9]{1,9}(?:\.[0-9]{1,2})?\z/'],
            'price_max' => ['bail', 'nullable', 'string', 'regex:/\A[0-9]{1,9}(?:\.[0-9]{1,2})?\z/'],
        ], [...WebsiteValidation::messages($locale),
            'price_min.regex' => __('website.validation.invalid', [], $locale),
            'price_max.regex' => __('website.validation.invalid', [], $locale),
        ], WebsiteValidation::attributes($locale));
        foreach (['price_min', 'price_max'] as $field) {
            if (isset($filters[$field])) {
                $filters[$field] = PublicCatalogPriceFilter::decimal(PublicCatalogPriceFilter::cents($filters[$field]));
            }
        }
        $priceActive = isset($filters['price_min']) || isset($filters['price_max']);
        if (isset($filters['price_min'], $filters['price_max'])
            && PublicCatalogPriceFilter::cents($filters['price_min']) > PublicCatalogPriceFilter::cents($filters['price_max'])) {
            throw ValidationException::withMessages(['price_max' => __('website.validation.invalid', [], $locale)]);
        }
        $checked = ! empty($filters['starts_on']) && ! empty($filters['ends_on']);
        // Chosen dates show only free vehicles unless the visitor unticks the box (the form then sends only_available=0).
        if ($checked && ! $request->has('only_available')) {
            $filters['only_available'] = true;
        }
        if ($priceActive && ! $checked) {
            throw ValidationException::withMessages(['starts_on' => __('website.validation.dates', [], $locale)]);
        }
        $categoryMinimums = array_column($categoryOptions, 'minimum_days', 'id');
        $minimumDays = isset($filters['category_id']) ? $categoryMinimums[$filters['category_id']] : app(CustomerRentalPolicy::class)->minimumDays();
        $priceEnabled = $checked && RentalPeriod::fromStrings($filters['starts_on'], $filters['ends_on'])->totalDays() >= $minimumDays;
        if ($priceActive && ! $priceEnabled) {
            throw ValidationException::withMessages(['ends_on' => __('website.errors.minimum_rental_days', [], $locale)]);
        }
        $priceFilter = ['enabled' => $priceEnabled, 'active' => $priceActive, 'currency' => (string) config('business.currency'),
            'range_min' => null, 'range_max' => null, 'minimum_days' => $minimumDays];
        $filterOptions = [];
        foreach (['brand', 'model', 'color', 'engine_cc', 'year', 'seats', 'abs', 'transmission'] as $field) {
            $filterOptions[$field] = (clone $base)->whereNotNull($field)->distinct()->orderBy($field)->pluck($field)->all();
        }
        $query = clone $base;
        if (isset($filters['category_id'])) {
            $query->where('category_id', $filters['category_id']);
        }
        foreach (array_keys($filterOptions) as $field) {
            if (isset($filters[$field]) && $filters[$field] !== '') {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['q'])) {
            $query->whereLike('name', '%'.$filters['q'].'%');
        }
        $priced = $priceEnabled ? app(PublicCatalogPriceFilter::class)->evaluate($query, $filters['starts_on'], $filters['ends_on'],
            $filters['price_min'] ?? null, $filters['price_max'] ?? null, ! empty($filters['only_available'])) : null;
        if ($priced !== null) {
            $priceFilter['range_min'] = $priced['range_min'];
            $priceFilter['range_max'] = $priced['range_max'];
            if ($priceActive) {
                $query->whereIn('vehicles.id', $priced['matching_ids']);
            }
        }
        $summaryQuery = (clone $query)->select('vehicles.id');
        if ($priced !== null) {
            $availableCount = count(array_filter($priced['matching_ids'], fn (int $id): bool => $priced['availability'][$id]));
            $availabilitySummary = ['checked' => true, 'total' => count($priced['matching_ids']),
                'available' => $availableCount, 'unavailable' => count($priced['matching_ids']) - $availableCount];
        } elseif ($checked) {
            $summaryQuery->withExists(['occupancies as public_busy' => fn (Builder $q) => app(PublicAvailability::class)->blocking($q, $filters['starts_on'], $filters['ends_on'])]);
            $summary = DB::query()->fromSub($summaryQuery, 'matched_catalog')
                ->selectRaw('COUNT(*) AS total, SUM(CASE WHEN public_busy THEN 1 ELSE 0 END) AS unavailable')->first();
            $availabilitySummary = ['checked' => true, 'total' => (int) $summary->total,
                'available' => (int) $summary->total - (int) $summary->unavailable, 'unavailable' => (int) $summary->unavailable];
        } else {
            $availabilitySummary = ['checked' => false, 'total' => $summaryQuery->count(), 'available' => null, 'unavailable' => null];
        }
        if ($checked && ! empty($filters['only_available'])) {
            if ($priced !== null) {
                $query->whereIn('vehicles.id', array_keys(array_filter($priced['availability'])));
            } else {
                $query->whereDoesntHave('occupancies', fn (Builder $q) => $q->where('blocks_availability', true)
                    ->where('starts_on', '<=', $filters['ends_on'])->where('ends_on', '>=', $filters['starts_on']));
            }
        }
        $models = $query->orderBy('sort_order')->orderBy('id')->paginate(12);
        $vehicles = new LengthAwarePaginator($this->catalog->presentMany($models->getCollection(), $locale, $filters,
            $priced['pricing'] ?? [], $priced['availability'] ?? null),
            $models->total(), $models->perPage(), $models->currentPage(), $models->getOptions());
        $vehicles->appends($filters);

        return $this->page($request, 'catalog', compact('vehicles', 'catalog', 'filters', 'filterOptions', 'categoryOptions', 'availabilitySummary', 'priceFilter'));
    }

    public function vehicle(Request $request, string $locale, string $slug): Response|RedirectResponse
    {
        $model = $this->catalog->find((int) explode('-', $slug, 2)[0]);
        if ($slug !== $this->catalog->slug($model)) {
            $dates = $request->validate($this->dateRules(false), WebsiteValidation::messages($locale), WebsiteValidation::attributes($locale));

            return redirect()->route('website.vehicle', ['locale' => $locale, 'slug' => $this->catalog->slug($model), ...$dates], 301);
        }

        // The first visit makes the sharp website copies of photos uploaded before they existed.
        $variants = app(VehiclePhotoVariants::class);
        foreach ($model->photos as $photo) {
            if ($photo->disk === 'public') {
                $variants->ensure('public', (string) $photo->file_path);
            }
        }

        return $this->page($request, 'vehicle', $this->vehicleData($request, $locale, $model));
    }

    public function booking(Request $request, string $locale, string $vehicle): Response
    {
        $model = $this->catalog->find((int) $vehicle);
        $this->ownerHash($request);
        $dates = null;
        if ($request->session()->hasOldInput('starts_on') || $request->session()->hasOldInput('ends_on')) {
            // Match the repopulated form, not a different query period. Invalid
            // flashed dates stay editable without a quote or a redirect loop.
            $validator = Validator::make($request->session()->getOldInput(), $this->dateRules(false));
            $dates = $validator->fails() ? [] : $validator->validated();
        }

        return $this->page($request, 'booking', [
            ...$this->vehicleData($request, $locale, $model, $dates), 'idempotencyKey' => (string) Str::uuid(),
            'submitUrl' => route('website.booking.store', ['locale' => $locale, 'vehicle' => $model->id]),
            'contactChannels' => ['telegram_username', 'whatsapp', 'phone', 'email'],
            'phoneCountries' => app(PhoneNumberService::class)->countries($locale),
            'phoneDefaultCountry' => 'TH',
        ]);
    }

    public function store(StoreGuestBookingRequest $request, string $locale, string $vehicle, GuestBookingService $bookings): RedirectResponse
    {
        abort_unless($this->acceptingRequests($locale), 503);
        try {
            $account = $this->customerAccount();
            $booking = DB::transaction(function () use ($request, $vehicle, $locale, $bookings, $account): Booking {
                $access = app(CustomerBookingAccess::class);
                $current = $account === null ? null : app(CustomerIdentityService::class)->active($account->id, true);
                if ($current !== null && $current->session_version !== $account->session_version) {
                    throw new CustomerAuthException('customer_sign_in_required', 401);
                }
                $ownerHash = $this->ownerHash($request);
                if ($current !== null) {
                    // Stable account-level retries survive a new browser session.
                    // New guest history is still claimed only by explicit action.
                    $storedOwner = DB::table('website_booking_requests')->where('customer_account_id', $current->id)
                        ->where('idempotency_key', $request->validated('idempotency_key'))->value('owner_hash');
                    if (is_string($storedOwner)) {
                        $ownerHash = $storedOwner;
                    }
                }
                $booking = $bookings->create((int) $vehicle, $locale, $ownerHash, $request->validated(),
                    $current?->customer()->firstOrFail(), $current === null ? null : fn (Booking $created) => $access->attachNew($current, $created));
                $access->assertReplayAccess($current, $booking);

                return $booking;
            }, 3);
        } catch (PricingException|BookingException $exception) {
            throw ValidationException::withMessages(['starts_on' => $this->errorMessage($exception->errorCode, $locale)])->status($exception->httpStatus);
        }

        return redirect()->route('website.status', ['locale' => $locale, 'reference' => $booking->public_id], 303);
    }

    public function status(Request $request, string $locale, string $reference): Response
    {
        $owner = $request->session()->get('website_owner');
        $account = $this->customerAccount();
        $model = Booking::query()->where('public_id', $reference)->with(['vehicle', 'latestPriceSnapshot'])->firstOrFail();
        app(WebsiteBookingOwnership::class)->assertOwns($request, $model);
        $linkedOwner = DB::table('customer_account_bookings')->where('booking_id', $model->id)->value('customer_account_id');
        $guestOwns = is_string($owner) && DB::table('website_booking_requests')->where('booking_id', $model->id)
            ->where('owner_hash', hash('sha256', $owner))->exists();
        $submission = DB::table('website_booking_requests')->where('booking_id', $model->id)->first();
        $snapshot = $model->latestPriceSnapshot;
        $booking = [
            'reference' => $model->public_id, 'status' => $model->bookingStatus()->value,
            'starts_on' => substr((string) $model->getRawOriginal('starts_on'), 0, 10), 'ends_on' => substr((string) $model->getRawOriginal('ends_on'), 0, 10),
            'pickup_time' => $model->pickup_time === null ? null : substr($model->pickup_time, 0, 5), 'return_time' => $model->return_time === null ? null : substr($model->return_time, 0, 5),
            'vehicle_name' => $model->vehicle->name, 'price' => $snapshot ? ['final_total' => (int) $snapshot->final_total, 'currency' => $snapshot->currency,
                'total_days' => (int) $snapshot->total_days, 'daily_average' => $snapshot->total_days > 0 ? number_format((int) $snapshot->final_total / (int) $snapshot->total_days, 2, '.', '') : null] : null,
            'pending_expires_at' => $model->pendingExpiresAt()?->toIso8601String(),
            'contact_channel' => $submission?->contact_channel, 'contact_delivery' => 'manual', 'terms_version' => $model->terms_version,
            'payments' => $model->paymentsSummary(),
            'can_claim' => $linkedOwner === null && $guestOwns && $account !== null,
            'cancellation' => app(CustomerCancellationPolicy::class)->describe($model),
            'cancel_url' => route('website.booking.cancel', ['locale' => $locale, 'reference' => $model->public_id], false),
        ];
        if ($booking['can_claim']) {
            $booking['claim_url'] = '/'.$locale.'/account/claim/'.$model->public_id;
        }
        // A rental with a bike swap is one booking for the customer: whole dates, bikes in order, one total.
        $chain = app(BookingSwapChain::class)->summary($model);
        if ($chain !== null) {
            $booking = [...$booking, 'starts_on' => $chain['starts_on'], 'ends_on' => $chain['ends_on'],
                'pickup_time' => $chain['pickup_time'], 'return_time' => $chain['return_time'],
                'vehicle_name' => implode(' → ', $chain['vehicle_names'])];
            if ($chain['total'] !== null && $booking['price'] !== null) {
                $booking['price'] = ['final_total' => $chain['total']['final_total'], 'currency' => $chain['total']['currency'],
                    'total_days' => $chain['total_days'], 'daily_average' => number_format($chain['total']['final_total'] / max(1, $chain['total_days']), 2, '.', '')];
            }
        }

        return $this->page($request, 'status', compact('booking'));
    }

    public function cancel(Request $request, string $locale, string $reference, BookingService $bookings): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:2000'], 'confirmation' => ['required', 'accepted']]);
        try {
            $booking = DB::transaction(function () use ($request, $reference, $bookings, $data): Booking {
                $candidate = Booking::query()->where('public_id', $reference)->firstOrFail();
                app(BookingAvailabilityService::class)->lockVehicle((int) $candidate->vehicle_id);
                $locked = Booking::query()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
                app(WebsiteBookingOwnership::class)->assertOwns($request, $locked, true);

                return $bookings->cancelByClient($locked, BookingActor::customer((int) $locked->customer_id),
                    $data['reason'] ?? null, requestId: $request->attributes->get('request_id'));
            }, 3);
        } catch (BookingException $exception) {
            if ($request->expectsJson()) {
                return response()->json(['error' => ['code' => $exception->errorCode, 'cancellation' => $exception->context]], $exception->httpStatus);
            }
            $key = match ($exception->errorCode) {
                'client_cancellation_requires_manager' => ($exception->context['unavailable_reason'] ?? '') === 'pickup_time_missing' ? 'cancel_missing_time' : 'cancel_too_late',
                'booking_request_expired' => 'cancel_expired',
                default => 'cancel_unavailable',
            };

            return redirect()->route('website.status', compact('locale', 'reference'), 303)->withErrors(['cancellation' => __('website.'.$key, ['days' => CustomerCancellationPolicy::cancellationDays()], $locale)]);
        }
        if ($request->expectsJson()) {
            return response()->json(['data' => ['reference' => $booking->public_id, 'status' => $booking->bookingStatus()->value,
                'cancellation' => app(CustomerCancellationPolicy::class)->describe($booking)]]);
        }

        return redirect()->route('website.status', compact('locale', 'reference'), 303)->with('cancellation_success', true);
    }

    public function quote(Request $request, string $locale, string $vehicle): JsonResponse
    {
        $dates = $request->validate($this->dateRules(true), WebsiteValidation::messages($locale), WebsiteValidation::attributes($locale));
        $model = $this->catalog->find((int) $vehicle);
        $available = app(BookingAvailabilityService::class)->isAvailable($model, $dates['starts_on'], $dates['ends_on'], pickupTime: '12:00', returnTime: '12:00');
        if (! $available) {
            return response()->json(['error' => ['code' => 'vehicle_unavailable']], 409);
        }
        try {
            return response()->json(['data' => ['available' => true, 'quote' => $this->catalog->quote($model, $dates['starts_on'], $dates['ends_on']),
                'pickup_time' => '12:00', 'return_time' => '12:00', 'timezone' => 'Asia/Bangkok']]);
        } catch (PricingException|BookingException $exception) {
            return response()->json(['error' => ['code' => $exception->errorCode]], $exception->httpStatus);
        }
    }

    public function availability(Request $request, string $locale, string $vehicle): JsonResponse
    {
        $dates = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'selected_starts_on' => ['nullable', 'date_format:Y-m-d'],
        ], WebsiteValidation::messages($locale), WebsiteValidation::attributes($locale));
        if (CarbonImmutable::parse($dates['from'])->diffInDays(CarbonImmutable::parse($dates['to'])) > 366) {
            throw ValidationException::withMessages(['to' => __('website.validation.dates', [], $locale)]);
        }
        $model = $this->catalog->find((int) $vehicle);

        try {
            return response()->json(['data' => app(PublicAvailability::class)->calendar($model, $dates['from'], $dates['to'], $dates['selected_starts_on'] ?? null)]);
        } catch (PricingException $exception) {
            return response()->json(['error' => ['code' => $exception->errorCode]], $exception->httpStatus);
        }
    }

    public function policy(Request $request, string $locale, string $policy): Response
    {
        return $this->page($request, 'policy', ['policy' => $policy, 'policyContent' => config("website.policies.$policy.$locale"),
            ...($policy === 'contact' ? ['contactForm' => $this->contactForm($locale)] : [])]);
    }

    public function prepareContact(PrepareWebsiteContactRequest $request, string $locale, WebsiteContactDraft $drafts): Response|JsonResponse
    {
        $fields = array_replace(['name' => '', 'starts_on' => null, 'ends_on' => null, 'message' => ''], $request->validated());
        $draft = $drafts->prepare($fields, $locale);
        if ($request->expectsJson()) {
            return response()->json(['data' => ['draft' => $draft, 'fields' => $fields]])
                ->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer')->header('X-Robots-Tag', 'noindex, nofollow');
        }

        return $this->page($request, 'policy', ['policy' => 'contact', 'policyContent' => config("website.policies.contact.$locale"),
            'contactForm' => $this->contactForm($locale, $fields, $draft)])
            ->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    /** @param array<string,mixed> $fields
     * @param  array<string,mixed>|null  $draft
     * @return array<string,mixed>
     */
    private function contactForm(string $locale, array $fields = [], ?array $draft = null): array
    {
        return ['action' => route('website.contact.prepare', ['locale' => $locale], false),
            'fields' => array_replace(['name' => '', 'starts_on' => '', 'ends_on' => '', 'message' => ''], $fields), 'draft' => $draft];
    }

    public function robots(): Response
    {
        // Crawlers must be able to receive the private routes' noindex response.
        // Ownership checks and private headers, not robots rules, protect data.
        $body = $this->indexable() ? "User-agent: *\nAllow: /\nSitemap: ".$this->origin()."/sitemap.xml\n" : "User-agent: *\nDisallow: /\n";

        return response($body, 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    public function sitemap(): Response
    {
        $urls = [];
        if ($this->indexable()) {
            foreach (config('website.locales') as $locale) {
                $urls[] = $this->origin().'/'.$locale;
                foreach (['cars', 'scooters'] as $catalog) {
                    $urls[] = $this->origin().'/'.$locale.'/'.$catalog;
                }
                foreach (['how-it-works', 'island-guide', 'policies/contact'] as $page) {
                    $urls[] = $this->origin().'/'.$locale.'/'.$page;
                }
                foreach ($this->catalog->query()->orderBy('id')->get() as $vehicle) {
                    $urls[] = $this->origin().'/'.$locale.'/vehicles/'.$this->catalog->slug($vehicle);
                }
            }
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
        foreach ($urls as $url) {
            $xml .= '<url><loc>'.htmlspecialchars($url, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</loc></url>';
        }

        return response($xml.'</urlset>', 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    /** @param Builder<Vehicle> $base
     * @return list<array{id:int,name:string,minimum_days:int}>
     */
    private function categoryOptions(Builder $base): array
    {
        return array_values(Category::query()->whereIn('id', (clone $base)->select('category_id'))->where('is_active', true)
            ->orderBy('sort_order')->orderBy('name')->get(['id', 'name'])->map(fn (Category $category): array => ['id' => $category->id, 'name' => $category->name,
                'minimum_days' => app(CustomerRentalPolicy::class)->minimumDays((int) $category->id)])->all());
    }

    /**
     * @param  array<string, mixed>|null  $dates
     * @return array<string, mixed>
     */
    private function vehicleData(Request $request, string $locale, Vehicle $model, ?array $dates = null): array
    {
        $dates ??= $request->validate($this->dateRules(false), WebsiteValidation::messages($locale), WebsiteValidation::attributes($locale));
        $vehicle = $this->catalog->present($model, $locale, $dates);
        $quote = $vehicle['quote'];
        $quoteError = null;
        if (! empty($dates['starts_on']) && ! empty($dates['ends_on'])) {
            if ($vehicle['availability']['status'] === 'unavailable') {
                $quote = null;
                $quoteError = 'vehicle_unavailable';
            } elseif ($quote === null) {
                $quoteError = 'pricing_unavailable';
                try {
                    app(CustomerRentalPolicy::class)->assertAllowed($model,
                        RentalPeriod::fromStrings($dates['starts_on'], $dates['ends_on']));
                } catch (BookingException $exception) {
                    $quoteError = $exception->errorCode;
                }
            }
        }

        $related = $this->catalog->query()->where('type', $model->getRawOriginal('type'))->whereKeyNot($model->id)
            ->orderBy('sort_order')->orderBy('id')->limit(4)->get();

        return [
            'vehicle' => $vehicle, 'dates' => ['starts_on' => $dates['starts_on'] ?? null, 'ends_on' => $dates['ends_on'] ?? null],
            'relatedVehicles' => $this->catalog->presentMany($related, $locale, $dates)->values()->all(),
            'quote' => $quote, 'quoteError' => $quoteError,
            'quoteErrorMessage' => $quoteError === null ? null : $this->errorMessage($quoteError, $locale),
            'availabilityUrl' => route('website.availability', ['locale' => $locale, 'vehicle' => $model->id]),
            'quoteUrl' => route('website.quote', ['locale' => $locale, 'vehicle' => $model->id]),
        ];
    }

    /** @param array<string,mixed> $data */
    public function customerPage(Request $request, string $view, array $data): Response
    {
        abort_unless(in_array($view, ['customer-login', 'customer-account', 'customer-email-password', 'customer-bot-login', 'offer'], true), 404);

        return $this->page($request, $view, $data);
    }

    private function customerAccount(): ?CustomerAccount
    {
        if (! config('customer_auth.enabled')) {
            return null;
        }
        $account = Auth::guard('customer_web')->user();

        return $account instanceof CustomerAccount ? $account : null;
    }

    /** @param array<string, mixed> $data */
    private function page(Request $request, string $view, array $data): Response
    {
        $locale = $request->route('locale');
        $cmsKey = $view === 'catalog' ? $data['catalog'] : ($view === 'policy' ? $data['policy'] : $view);
        $data = app(WebsitePageAssembler::class)->assemble($cmsKey, $locale, $data, $data['dates'] ?? $data['filters'] ?? []);
        $bundledTerms = WebsitePolicies::bundledTerms($locale);
        if ($view === 'policy' && $data['policy'] === 'terms' && $bundledTerms) {
            // The displayed document must match the version accepted by the form.
            $data['cms_page'] = null;
            $data['rentalTermsPartial'] = 'website.partials.rental-terms.'.$locale;
        }
        $cmsSettings = $data['cms_settings'] ?? null;
        $siteName = $cmsSettings['business']['name'] ?? config('website.name');
        $navigation = ['home' => route('website.home', ['locale' => $locale])];
        foreach (['cars', 'scooters'] as $catalog) {
            $navigation[$catalog] = route('website.catalog', ['locale' => $locale, 'catalog' => $catalog]);
        }
        foreach (['how-it-works', 'island-guide'] as $page) {
            $navigation[$page] = route('website.'.$page, ['locale' => $locale]);
        }
        foreach (['terms', 'privacy', 'contact'] as $policy) {
            $navigation[$policy] = route('website.policy', ['locale' => $locale, 'policy' => $policy]);
        }
        $languages = [];
        $pageRoute = $request->routeIs('website.contact.prepare') ? 'website.policy' : $request->route()->getName();
        $pageParameters = $request->routeIs('website.contact.prepare') ? ['locale' => $locale, 'policy' => 'contact'] : $request->route()->parameters();
        if (in_array($view, ['customer-email-password', 'customer-bot-login'], true)) {
            $pageRoute = 'website.customer.login';
            $pageParameters = ['locale' => $locale];
        }
        $languageQuery = [];
        $queryCandidate = $data['filters'] ?? $data['dates'] ?? [];
        if (is_array($queryCandidate)) {
            foreach (['starts_on', 'ends_on', 'q', 'brand', 'model', 'engine_cc', 'color', 'abs', 'seats', 'transmission', 'year', 'page', 'category_id', 'only_available', 'price_min', 'price_max'] as $field) {
                $value = $queryCandidate[$field] ?? null;
                if (is_scalar($value) && $value !== '') {
                    $languageQuery[$field] = $value;
                }
            }
        }
        foreach (config('website.locales') as $language) {
            $languages[] = ['locale' => $language, 'url' => route($pageRoute, [...$pageParameters, ...$languageQuery, 'locale' => $language])];
        }
        $contactValidation = $request->attributes->get('website_contact_private') === true;
        $private = $contactValidation || ($view === 'policy' && $data['policy'] === 'privacy') || in_array($view, ['booking', 'status', 'offer'], true) || str_starts_with($view, 'customer-') || $request->routeIs('website.contact.prepare');
        $path = $request->routeIs('website.contact.prepare') ? '/'.$locale.'/policies/contact' : '/'.ltrim($request->path(), '/');
        if (str_starts_with($view, 'customer-')) {
            $path = '/'.$locale.($view === 'customer-account' ? '/account' : '/account/login');
        }
        $canonical = $this->origin().$path;
        $titleKey = 'website.meta.'.str_replace('-', '_', $view === 'catalog' ? $data['catalog'] : ($view === 'policy' ? $data['policy'] : $view)).'_title';
        $title = __($titleKey, [], $locale);
        if ($title === $titleKey) {
            $title = config('website.name');
        }
        if ($view === 'vehicle' || $view === 'booking') {
            $title = $data['vehicle']['name'].' | '.config('website.name');
        }
        $descriptionKey = 'website.meta.description';
        $description = __($descriptionKey, [], $locale);
        $cmsMetadata = $data['vehicle']['presentation'] ?? $data['cms_page'] ?? null;
        if (! $private && is_array($cmsMetadata)) {
            $title = $cmsMetadata['meta_title'] ?: $title;
            $description = $cmsMetadata['meta_description'] ?: $description;
        }
        $seo = [
            'title' => $title, 'description' => $description === $descriptionKey ? config('website.name') : $description,
            'canonical' => $canonical, 'robots' => ! $private && $request->query() === [] && $this->indexable() ? 'index, follow' : 'noindex, nofollow',
            'hreflang' => $private ? [] : array_map(fn ($language) => ['locale' => $language['locale'], 'url' => $this->origin().parse_url($language['url'], PHP_URL_PATH)], $languages),
            // Link preview in messengers: the owner's "share" picture from Website design, or the built-in one.
            'og_image' => $private ? null : $this->origin().parse_url(app(WebsiteImages::class)->src('share'), PHP_URL_PATH),
            'json_ld' => [],
        ];
        // A booking link gets its own preview (vehicle photo, number, dates, price) but stays out of search.
        if ($view === 'offer' && is_array($data['offer_preview'] ?? null)) {
            $seo['title'] = (string) $data['offer_preview']['title'];
            $seo['description'] = (string) $data['offer_preview']['description'];
            $image = $data['offer_preview']['image'] ?? null;
            $seo['og_image'] = is_string($image) && $image !== ''
                ? $this->origin().parse_url($image, PHP_URL_PATH)
                : $this->origin().parse_url(app(WebsiteImages::class)->src('share'), PHP_URL_PATH);
        }
        if (! $private && ! empty($cmsMetadata['cover']['variants']['card_2x']['url'])) {
            $seo['og_image'] = $this->origin().parse_url($cmsMetadata['cover']['variants']['card_2x']['url'], PHP_URL_PATH);
        }
        if (! $private) {
            $seo['json_ld'][] = ['@context' => 'https://schema.org', '@type' => 'Organization', 'name' => $siteName, 'url' => $this->origin().'/'.$locale];
            if ($view === 'vehicle') {
                $seo['json_ld'][] = ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => [
                    ['@type' => 'ListItem', 'position' => 1, 'name' => $siteName, 'item' => $this->origin().'/'.$locale],
                    ['@type' => 'ListItem', 'position' => 2, 'name' => $data['vehicle']['presentation']['title'] ?? $data['vehicle']['name'], 'item' => $canonical],
                ]];
            }
        }
        $contacts = array_filter(config('website.contacts'), fn ($url) => is_string($url)
            && (str_starts_with($url, 'https://') || str_starts_with($url, 'mailto:')) && ! preg_match('/[\x00-\x20]/', $url));
        $support = app(CustomerCancellationPolicy::class)->support();
        $publicContacts = $cmsSettings === null ? $contacts : array_filter($cmsSettings['contacts']);
        // Keep saved CMS/config content intact, but never render a different
        // Telegram recipient from the business-owned support contact.
        unset($publicContacts['telegram']);
        if ($support['support_url'] !== null) {
            $publicContacts['telegram'] = $support['support_url'];
        }
        $reviews = app(VerifiedWebsiteReviews::class)->forLocale($locale);
        $customerAuthenticated = $this->customerAccount() !== null;
        $signInProviders = app(OidcProviderCatalog::class);
        $website = [
            'name' => $siteName, 'demo' => (bool) config('website.demo'), 'contacts' => $publicContacts,
            'business' => array_filter(config('website.business')), 'terms_version' => config('website.terms_version'),
            'opening_hours' => $cmsSettings['opening_hours'][$locale] ?? null,
            'channels' => array_fill_keys(['telegram_username', 'whatsapp', 'phone', 'email'], 'manual'),
            'accepting_requests' => $this->acceptingRequests($locale),
            'privacy_available' => WebsitePolicies::privacyAvailable($locale),
            'today_date' => WebsitePickupDate::today()->format('Y-m-d'),
            'earliest_pickup_date' => WebsitePickupDate::earliest()->format('Y-m-d'),
            'minimum_rental_days' => app(CustomerRentalPolicy::class)->minimumDays(),
            'support' => $support,
            'reviews' => $reviews,
            'review_source_url' => $reviews['source_url'] ?? app(VerifiedWebsiteReviews::class)->sourceUrl(),
            'customer_auth' => ['enabled' => $customerAuthenticated || $signInProviders->enabled('google') || $signInProviders->enabled('telegram')
                || app(CustomerEmailAuth::class)->enabled() || app(CustomerBotLogin::class)->enabled(),
                'authenticated' => $customerAuthenticated,
                'login_url' => app(CustomerAuthReturn::class)->loginUrl($request, $locale), 'account_url' => '/'.$locale.'/account'],
        ];
        if ($cmsSettings !== null) {
            $website['business'] = array_filter(array_intersect_key($cmsSettings['business'], array_flip(['legal_name', 'address', 'telephone'])));
            $website['navigation_order'] = WebsiteSettings::publicNavigation($cmsSettings['navigation']);
            $website['footer_note'] = $cmsSettings['footer_note'][$locale] ?? '';
        }

        return response()->view('website.'.$view, [...$data, ...compact('locale', 'website', 'navigation', 'languages', 'seo')]);
    }

    /** @return array<string, list<string>> */
    private function dateRules(bool $required): array
    {
        return [
            'starts_on' => [$required ? 'required' : 'nullable', 'required_with:ends_on', 'date_format:Y-m-d', 'after_or_equal:'.WebsitePickupDate::earliest()->format('Y-m-d')],
            'ends_on' => [$required ? 'required' : 'nullable', 'required_with:starts_on', 'date_format:Y-m-d', 'after:starts_on', 'before_or_equal:'.now('Asia/Bangkok')->addYears(2)->format('Y-m-d')],
        ];
    }

    private function ownerHash(Request $request): string
    {
        if (! is_string($request->session()->get('website_owner'))) {
            $request->session()->put('website_owner', Str::random(64));
        }

        return hash('sha256', $request->session()->get('website_owner'));
    }

    private function acceptingRequests(string $locale): bool
    {
        return WebsitePolicies::acceptingRequests($locale);
    }

    private function indexable(): bool
    {
        return WebsiteSettings::indexable();
    }

    private function origin(): string
    {
        return WebsiteSettings::origin();
    }

    private function errorMessage(string $code, string $locale): string
    {
        if ($code === 'rental_start_too_early') {
            return __('website.pickup_date_unavailable', ['date' => WebsitePickupDate::earliest()->toDateString()], $locale);
        }
        $key = 'website.errors.'.$code;
        $message = __($key, [], $locale);

        return $message === $key ? __('website.quote_error', [], $locale) : $message;
    }
}
