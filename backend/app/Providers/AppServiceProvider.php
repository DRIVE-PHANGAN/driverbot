<?php

namespace App\Providers;

use App\Domain\Administration\Services\AdminPinService;
use App\Domain\Bookings\Services\BookingStatusMutationGuard;
use App\Domain\CustomerAuth\Services\CustomerAuthContext;
use App\Domain\CustomerAuth\Services\OidcTransport;
use App\Domain\Integrations\GoogleCalendar\Contracts\GoogleCalendarOperationProcessor;
use App\Domain\Integrations\GoogleCalendar\Services\DisabledGoogleCalendarOperationProcessor;
use App\Domain\Integrations\GoogleCalendar\Services\GoogleApiCalendarOperationProcessor;
use App\Domain\Integrations\GoogleCalendar\Services\GoogleCalendarIntegrationState;
use App\Domain\Integrations\GoogleCalendar\Services\LocalGoogleCalendarOperationProcessor;
use App\Domain\Website\WebsitePreviewGuard;
use App\Http\Responses\BotApiResponse;
use App\Models\ServiceApiClient;
use App\Models\User;
use App\Observers\AdminTelegramBindingLifecycleObserver;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(BookingStatusMutationGuard::class);
        $this->app->singleton(WebsitePreviewGuard::class);
        $this->app->singleton(OidcTransport::class, fn () => new OidcTransport);
        $this->app->bind(GoogleCalendarOperationProcessor::class, function ($app) {
            if (! $app->make(GoogleCalendarIntegrationState::class)->canProcess()) {
                return $app->make(DisabledGoogleCalendarOperationProcessor::class);
            }

            return $app->make(config('google_calendar.driver') === 'google'
                ? GoogleApiCalendarOperationProcessor::class : LocalGoogleCalendarOperationProcessor::class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        if (config('website.preview.enabled') || config('website.block_outbound') || (config('website.demo') && app()->environment(['local', 'testing']))) {
            Http::preventStrayRequests();
        }

        RateLimiter::for('website-read', fn (Request $request) => Limit::perMinute(60)->by('website-read:'.$request->ip()));
        RateLimiter::for('website-submit', fn (Request $request) => Limit::perMinute(8)->by('website-submit:'.$request->ip()));
        RateLimiter::for('customer-native-auth', fn (Request $request) => [
            Limit::perMinute(10)->by('customer-native:ip:'.$request->ip()),
            Limit::perMinute(6)->by('customer-native:session:'.hash('sha256', $request->hasSession() ? $request->session()->getId() : $request->ip())),
        ]);
        RateLimiter::for('customer-auth-poll', fn (Request $request) => [
            Limit::perMinute(40)->by('customer-poll:session:'.app(CustomerAuthContext::class)->sessionHash($request)),
            Limit::perMinute(240)->by('customer-poll:ip:'.hash('sha256', (string) $request->ip())),
        ]);
        RateLimiter::for('customer-bot-auth', fn (Request $request) => Limit::perMinute(20)
            ->by('customer-bot:'.hash('sha256', (string) $request->input('telegram_id'))));
        RateLimiter::for('customer-auth', fn (Request $request) => [
            Limit::perMinute(20)->by('customer-auth-ip:'.hash('sha256', (string) $request->ip())),
            Limit::perMinute(8)->by('customer-auth-session:'.app(CustomerAuthContext::class)->sessionHash($request)),
        ]);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        User::observe(AdminTelegramBindingLifecycleObserver::class);

        Event::listen(Login::class, function (Login $event): void {
            if ($event->user instanceof User) {
                $event->user->forceFill(['last_login_at' => now()])->saveQuietly();
                if (request()->hasSession()) {
                    request()->session()->put('admin_session_version', $event->user->session_version);
                    // PinLoginController marks its own sessions after this; every other sign-in is a full one.
                    request()->session()->put(AdminPinService::SESSION_METHOD, 'full');
                    if ($event->user->role === 'booking_reviewer') {
                        // All login mechanisms (password, 2FA and passkey) honor intended.
                        // A saved owner-only destination must not strand the operator.
                        request()->session()->put('url.intended', route('bookings.index', absolute: false));
                    }
                }
            }
        });

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );

        RateLimiter::for('bot-api', function (Request $request): array {
            $client = $request->attributes->get('service_api_client');
            $serviceKey = match (true) {
                $client instanceof ServiceApiClient => "service:{$client->id}",
                default => "ip:{$request->ip()}",
            };
            $response = fn (Request $request) => BotApiResponse::error(
                $request,
                'rate_limit_exceeded',
                'Too many Bot API requests.',
                429,
            );
            $limits = [
                Limit::perMinute(max(1, (int) config('bot_api.service_rate_limit_per_minute', 600)))
                    ->by($serviceKey)
                    ->response($response),
            ];
            $telegramId = trim((string) $request->header('X-Telegram-User-ID', ''));

            if (preg_match('/^[1-9][0-9]{0,19}$/', $telegramId) === 1) {
                $limits[] = Limit::perMinute(max(1, (int) config('bot_api.user_rate_limit_per_minute', 90)))
                    ->by("{$serviceKey}:telegram:{$telegramId}")
                    ->response($response);
            }

            return $limits;
        });

        RateLimiter::for('admin-telegram-binding', function (Request $request): array {
            $client = $request->attributes->get('service_api_client');
            $serviceKey = $client instanceof ServiceApiClient
                ? "service:{$client->id}"
                : "ip:{$request->ip()}";
            $telegramId = trim((string) $request->header('X-Telegram-User-ID', ''));
            $actorKey = preg_match('/^[1-9][0-9]{0,19}$/', $telegramId) === 1
                ? "telegram:{$telegramId}"
                : 'telegram:missing';

            return [
                Limit::perMinute(max(1, (int) config('bot_api.binding_rate_limit_per_minute', 10)))
                    ->by("{$serviceKey}:admin-binding:{$actorKey}")
                    ->response(fn (Request $request) => BotApiResponse::error(
                        $request,
                        'rate_limit_exceeded',
                        'Too many Telegram binding attempts.',
                        429,
                    )),
            ];
        });

        RateLimiter::for('admin-telegram-binding-revoke', function (Request $request): array {
            $client = $request->attributes->get('service_api_client');
            $serviceKey = $client instanceof ServiceApiClient
                ? "service:{$client->id}"
                : "ip:{$request->ip()}";
            $telegramId = trim((string) $request->header('X-Telegram-User-ID', ''));
            $actorKey = preg_match('/^[1-9][0-9]{0,19}$/', $telegramId) === 1
                ? "telegram:{$telegramId}"
                : 'telegram:missing';

            return [
                Limit::perMinute(max(1, (int) config('bot_api.binding_revoke_service_rate_limit_per_minute', 120)))
                    ->by("{$serviceKey}:admin-binding-revoke:service")
                    ->response(fn (Request $request) => BotApiResponse::error(
                        $request,
                        'rate_limit_exceeded',
                        'Too many Telegram binding code revocation attempts.',
                        429,
                    )),
                Limit::perMinute(max(1, (int) config('bot_api.binding_revoke_rate_limit_per_minute', 30)))
                    ->by("{$serviceKey}:admin-binding-revoke:{$actorKey}")
                    ->response(fn (Request $request) => BotApiResponse::error(
                        $request,
                        'rate_limit_exceeded',
                        'Too many Telegram binding code revocation attempts.',
                        429,
                    )),
            ];
        });
    }
}
