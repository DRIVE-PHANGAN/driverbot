<?php

namespace App\Http\Controllers\Bookings;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use App\Domain\Availability\Services\TimelineColors;
use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Data\CreateBookingData;
use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Bookings\Presenters\AdminBookingPresenter;
use App\Domain\Bookings\Queries\AdminBookingQuery;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Bookings\Services\BookingSwapChain;
use App\Domain\Customers\Services\ManualCustomerService;
use App\Domain\Pricing\Exceptions\PricingException;
use App\Domain\Vehicles\Enums\VehicleType;
use App\Http\Controllers\Bookings\Concerns\HandlesBookingFailures;
use App\Http\Controllers\Controller;
use App\Http\Requests\Bookings\ListBookingsRequest;
use App\Http\Requests\Bookings\StoreManualBookingRequest;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Vehicle;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class BookingController extends Controller
{
    use HandlesBookingFailures;

    private const SAVED_FILTERS_KEY = 'admin.bookings.filters';

    /** Filters kept between visits; search, dates and a single vehicle are one-off and are not kept. */
    private const REMEMBERED_FILTERS = ['scope', 'event', 'delivery', 'status', 'source', 'vehicle_type', 'sort', 'direction', 'per_page'];

    public function index(
        ListBookingsRequest $request,
        AdminBookingQuery $query,
        AdminBookingPresenter $presenter,
    ): Response|RedirectResponse {
        // A plain visit to /bookings opens the tab and filters the admin chose last time.
        $saved = $request->session()->get(self::SAVED_FILTERS_KEY);

        if ($request->query() === [] && is_array($saved) && $saved !== []) {
            return redirect()->to('/bookings?'.http_build_query($saved));
        }

        $filters = $request->filters();

        if ($request->query() !== []) {
            $request->session()->put(self::SAVED_FILTERS_KEY, array_filter(
                array_intersect_key($filters, array_flip(self::REMEMBERED_FILTERS)),
                fn (mixed $value): bool => $value !== '' && $value !== null,
            ));
        }

        $reviewer = ! app(AdminCapabilityAuthorizer::class)->allows($request->user()?->id, 'manage');
        $bookings = $query->paginate($filters)->through(
            fn (Booking $booking): array => $reviewer ? $presenter->reviewerListItem($booking) : $presenter->listItem($booking),
        );
        $today = now((string) config('business.timezone'))->toDateString();
        $eventDates = [];
        foreach ($bookings->items() as $item) {
            $date = $item['next_event']['date'] ?? null;

            if (is_string($date)) {
                $eventDates[] = $date;
            }
        }
        $eventDays = $filters['sort'] === 'event' ? $query->eventDayCounts($filters, $eventDates) : [];

        return Inertia::render('bookings/Index', [
            'bookings' => $bookings,
            'filters' => $filters,
            'eventDays' => (object) $eventDays,
            'scopeCounts' => $query->scopeCounts(),
            'today' => $today,
            'summary' => [
                'pending' => $this->rentals(BookingStatus::Pending),
                'approved' => $this->rentals(BookingStatus::Approved),
                'active' => $this->rentals(BookingStatus::Active),
                'completed' => $this->rentals(BookingStatus::Completed),
                // A bike swap is not a pickup: only the first piece of a rental counts.
                'pickups_today' => Booking::query()
                    ->whereIn('status', [BookingStatus::Approved->value, BookingStatus::Active->value])
                    ->whereNull('swapped_from_booking_id')
                    ->whereDate('starts_on', $today)
                    ->count(),
                'returns_today' => Booking::query()
                    ->where('status', BookingStatus::Active->value)
                    ->whereDate('ends_on', $today)
                    ->count(),
            ],
            'options' => [
                'statuses' => array_column(BookingStatus::cases(), 'value'),
                'sources' => array_column(BookingSource::cases(), 'value'),
                'vehicle_types' => array_column(VehicleType::cases(), 'value'),
                'vehicles' => Vehicle::query()
                    ->orderBy('sort_order')
                    ->orderBy('name')
                    ->get(['id', 'name', 'type'])
                    ->map(fn (Vehicle $vehicle): array => [
                        'id' => (int) $vehicle->id,
                        'name' => (string) $vehicle->name,
                        'type' => (string) $vehicle->getRawOriginal('type'),
                    ]),
            ],
        ]);
    }

    /** Rentals in this status; a rental with a bike swap counts once. */
    private function rentals(BookingStatus $status): int
    {
        $query = Booking::query()->where('status', $status->value);
        app(BookingSwapChain::class)->onePerChain($query, fn ($previous) => $previous->where('status', $status->value));

        return $query->count();
    }

    public function create(Request $request): Response
    {
        $defaultCustomer = Customer::query()
            ->with('contacts')
            ->find($request->integer('customer_id'));

        return Inertia::render('bookings/Create', [
            'vehicles' => Vehicle::query()
                ->where('is_active', true)
                ->withCount(['priceTiers as active_price_tiers_count' => fn ($query) => $query->where('is_active', true)])
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get()
                ->map(fn (Vehicle $vehicle): array => [
                    'id' => (int) $vehicle->id,
                    'name' => (string) $vehicle->name,
                    'type' => (string) $vehicle->getRawOriginal('type'),
                    'inventory_code' => $vehicle->inventory_code,
                    'is_visible' => (bool) $vehicle->is_visible_for_booking,
                    'has_complete_pricing' => (int) $vehicle->getAttribute('active_price_tiers_count') === 15,
                ]),
            'defaults' => [
                'starts_on' => $request->string('starts_on')->toString(),
                'ends_on' => $request->string('ends_on')->toString(),
                'vehicle_id' => $request->integer('vehicle_id') ?: null,
            ],
            'default_customer' => $defaultCustomer instanceof Customer ? [
                'id' => (int) $defaultCustomer->id,
                'name' => (string) $defaultCustomer->name,
                'contacts' => $defaultCustomer->contacts->pluck('value')->map(fn ($value): string => (string) $value)->values()->all(),
            ] : null,
            'return_to' => $this->timelineReturnTo($request),
        ]);
    }

    public function store(
        StoreManualBookingRequest $request,
        ManualCustomerService $customers,
        BookingService $bookings,
    ): RedirectResponse {
        $data = $request->validated();
        $admin = $this->adminFrom($request);

        try {
            $booking = DB::transaction(function () use ($data, $admin, $customers, $bookings, $request): Booking {
                $customer = $data['customer_mode'] === 'link' ? $customers->placeholder() : $customers->resolve(
                    $data['customer_mode'] === 'existing' ? (int) $data['customer_id'] : null,
                    $this->nullable($data['customer_name'] ?? null),
                    $this->nullable($data['phone'] ?? null),
                    $this->nullable($data['telegram_username'] ?? null),
                );
                $booking = $bookings->create(
                    new CreateBookingData(
                        customerId: $customer->id,
                        vehicleId: (int) $data['vehicle_id'],
                        startsOn: (string) $data['starts_on'],
                        endsOn: (string) $data['ends_on'],
                        source: BookingSource::from((string) $data['source']),
                        initialStatus: BookingStatus::from((string) $data['initial_status']),
                        pickupTime: $this->nullable($data['pickup_time'] ?? null),
                        returnTime: $this->nullable($data['return_time'] ?? null),
                        clientComment: $this->nullable($data['client_comment'] ?? null),
                        helmetsQuantity: (int) ($data['helmets_quantity'] ?? 0),
                        deliveryRequired: (bool) ($data['delivery_required'] ?? false),
                        deliveryAddress: $this->nullable($data['delivery_address'] ?? null),
                        adminNote: $this->nullable($data['admin_note'] ?? null),
                        depositNote: $this->nullable($data['deposit_note'] ?? null),
                        rentalPolicyOverride: (bool) ($data['rental_policy_override'] ?? false),
                        rentalPolicyOverrideReason: $this->nullable($data['rental_policy_override_reason'] ?? null),
                        entryMode: $data['entry_mode'] ?? 'standard',
                        historicalReason: $this->nullable($data['historical_reason'] ?? null),
                        historicalConfirmed: (bool) ($data['historical_confirmed'] ?? false),
                        manualTotal: isset($data['manual_total']) ? (int) $data['manual_total'] : null,
                        manualPriceReason: $this->nullable($data['override_reason'] ?? null),
                    ),
                    BookingActor::admin($admin->id),
                    $this->requestId($request),
                );
                // Delivery prices can be typed in right away, like in the booking itself.
                $fees = [];
                foreach (['delivery_start_fee_thb', 'delivery_finish_fee_thb'] as $field) {
                    $fee = (int) ($data[$field] ?? 0);
                    if ($fee > 0) {
                        $fees[$field] = $fee;
                    }
                }
                if ($fees !== []) {
                    $booking->forceFill($fees)->save();
                }

                return $booking;
            });
        } catch (BookingException|PricingException $exception) {
            $this->throwAsValidation($exception);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Booking created.']);

        $timelineReturnTo = $this->timelineReturnTo($request);

        if ($request->boolean('return_to_timeline') && $timelineReturnTo !== null) {
            return redirect()->to($timelineReturnTo);
        }

        return $this->bookingShowRedirect($request, $booking);
    }

    public function show(Request $request, Booking $booking, AdminBookingPresenter $presenter): Response
    {
        $booking->load([
            'customer.contacts',
            'vehicle.photos',
            'priceSnapshots.overriddenByAdmin',
            'latestPriceSnapshot',
            'statusHistory.actorAdmin',
            'statusHistory.actorCustomer',
            'statusHistory.actorServiceClient',
            'documents',
            'createdByAdmin',
        ])->loadCount('documents');
        $canManage = app(AdminCapabilityAuthorizer::class)->allows($request->user()?->id, 'manage');
        $returnTo = $this->timelineReturnTo($request);

        return Inertia::render('bookings/Show', [
            'booking' => $canManage
                ? $presenter->detail($booking) : $presenter->reviewerDetail($booking),
            'return_to' => $returnTo,
            'status_colors' => fn () => (object) ($canManage && $returnTo !== null
                ? app(TimelineColors::class)->overrides() : []),
        ]);
    }

    private function nullable(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
