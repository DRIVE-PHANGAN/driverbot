<?php

use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\CustomerAuth\Exceptions\CustomerAuthException;
use App\Domain\CustomerAuth\Services\CustomerAuthReturn;
use App\Domain\Integrations\Bot\Exceptions\BotApiException;
use App\Domain\Pricing\Exceptions\PricingException;
use App\Http\Controllers\HealthController;
use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\AuthenticateServiceApiClient;
use App\Http\Middleware\EnsureAdminIsActive;
use App\Http\Middleware\EnsureAdminMayDelete;
use App\Http\Middleware\EnsureAdminSessionVersion;
use App\Http\Middleware\EnsureAdminTwoFactor;
use App\Http\Middleware\EnsureCustomerSession;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ResolveTelegramCustomer;
use App\Http\Middleware\SelectCustomerSession;
use App\Http\Middleware\WebsiteAdminAccess;
use App\Http\Middleware\WebsitePreviewAccess;
use App\Http\Responses\BotApiExceptionRenderer;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/health/live',
        then: function (): void {
            Route::get('/health/ready', HealthController::class)->name('health.ready');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(AssignRequestId::class);
        $middleware->append(AddSecurityHeaders::class);
        $middleware->append(WebsitePreviewAccess::class);
        $middleware->trustHosts(at: function (): array {
            $hosts = [];
            foreach ([(string) config('app.url'), config('website.enabled') ? (string) config('website.url') : ''] as $url) {
                $host = parse_url($url, PHP_URL_HOST);
                if (is_string($host) && $host !== '') {
                    $hosts[] = '^'.preg_quote($host, '~').'$';
                }
            }
            if (config('website.preview.enabled') && is_string(config('website.preview.host'))) {
                $hosts[] = '^'.preg_quote(config('website.preview.host'), '~').'$';
            }

            return array_values(array_unique($hosts));
        }, subdomains: false);

        $middleware->alias([
            'admin.active' => EnsureAdminIsActive::class,
            'service.api' => AuthenticateServiceApiClient::class,
            'telegram.customer' => ResolveTelegramCustomer::class,
        ]);
        $middleware->prependToPriorityList(
            ThrottleRequests::class,
            AuthenticateServiceApiClient::class,
        );
        $middleware->prependToPriorityList(StartSession::class, SelectCustomerSession::class);
        // Refuse before route-model binding, so a blocked delete never even loads the record.
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureAdminMayDelete::class);

        $middleware->encryptCookies(except: ['admin_locale', 'appearance', 'admin_style', 'sidebar_state']);

        $middleware->web(prepend: [SelectCustomerSession::class], append: [
            EnsureCustomerSession::class,
            EnsureAdminSessionVersion::class,
            EnsureAdminTwoFactor::class,
            EnsureAdminMayDelete::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['email', 'password', 'password_confirmation', 'token', 'challenge', 'confirmation_code', 'telegram_id']);
        $exceptions->render(function (CustomerAuthException $exception, Request $request) {
            if ($request->expectsJson()) {
                return response()->json(['error' => ['code' => $exception->errorCode]], $exception->httpStatus);
            }
            $locale = in_array($request->route('locale'), ['en', 'ru', 'uk'], true) ? $request->route('locale') : 'en';
            if ($request->routeIs('website.customer.login')) {
                return response(__('customer_auth.unavailable', [], $locale), $exception->httpStatus);
            }

            if ($exception->errorCode === 'customer_sign_in_required' && $request->isMethod('GET')) {
                app(CustomerAuthReturn::class)->remember($request, $request->getRequestUri());
            }

            return redirect()->to('/'.$locale.'/account/login')->withErrors(['auth' => __('customer_auth.failed', [], $locale)])
                ->with('auth_error', $exception->errorCode);
        });
        $exceptions->render(function (ValidationException $exception, Request $request): null {
            if ($request->routeIs('admin.website.*') && ! $request->expectsJson()) {
                // Image/preview GETs and another browser tab can update the shared
                // session previous URL. Preserve privacy/no-referrer while always
                // returning CMS validation to its owning editor, with normal old
                // input/errors handled by Laravel; never redirect to binary media.
                $exception->redirectTo(WebsiteAdminAccess::validationEditor($request));
            } elseif ($request->routeIs('website.booking.store') && ! $request->expectsJson()) {
                // Quote/media GETs also replace a guest session's previous URL.
                // Keep submitted dates/contact only in normal flashed old input,
                // never in the deterministic owning form's redirect URL.
                $exception->redirectTo(route('website.booking', [
                    'locale' => $request->route('locale'),
                    'vehicle' => $request->route('vehicle'),
                ]));
            }

            return null;
        });
        $exceptions->dontReportWhen(fn (Throwable $exception): bool => match (true) {
            $exception instanceof BotApiException => $exception->httpStatus < 500,
            $exception instanceof BookingException => $exception->httpStatus < 500,
            $exception instanceof PricingException => true,
            default => false,
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->render(function (Throwable $exception, Request $request): ?JsonResponse {
            if (! $request->is('api/v1/bot*')) {
                return null;
            }

            return app(BotApiExceptionRenderer::class)->render($request, $exception);
        });
    })->create();
