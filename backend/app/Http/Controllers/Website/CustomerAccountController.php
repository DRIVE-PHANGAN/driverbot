<?php

namespace App\Http\Controllers\Website;

use App\Domain\CustomerAuth\Exceptions\CustomerAuthException;
use App\Domain\CustomerAuth\Presenters\CustomerAccountPresenter;
use App\Domain\CustomerAuth\Services\CustomerAuthContext;
use App\Domain\CustomerAuth\Services\CustomerAuthReturn;
use App\Domain\CustomerAuth\Services\CustomerBookingAccess;
use App\Domain\CustomerAuth\Services\CustomerBotLogin;
use App\Domain\CustomerAuth\Services\CustomerEmailAuth;
use App\Domain\CustomerAuth\Services\CustomerIdentityService;
use App\Domain\CustomerAuth\Services\CustomerOidcFlow;
use App\Domain\CustomerAuth\Services\OidcProviderCatalog;
use App\Http\Controllers\Controller;
use App\Models\CustomerAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class CustomerAccountController extends Controller
{
    public function login(Request $request, string $locale): Response
    {
        app(CustomerAuthContext::class)->assertWebsite($request);
        app(CustomerAuthReturn::class)->capture($request);

        return $this->render($request, 'customer-login', ['providers' => $this->providers($locale), 'account' => null,
            'emailEnabled' => app(CustomerEmailAuth::class)->enabled(),
            'botEnabled' => app(CustomerBotLogin::class)->enabled(),
            'authError' => $request->session()->has('auth_error') ? __('customer_auth.failed', [], $locale) : null]);
    }

    public function start(Request $request, string $locale, string $provider, CustomerOidcFlow $flow): RedirectResponse
    {
        return redirect()->away($flow->begin($request, $provider, $locale));
    }

    public function link(Request $request, string $locale, string $provider, CustomerOidcFlow $flow): RedirectResponse
    {
        app(CustomerAuthReturn::class)->remember($request, '/'.$locale.'/account');

        return redirect()->away($flow->begin($request, $provider, $locale, $this->current($request)));
    }

    public function callback(Request $request, string $locale, string $provider, CustomerOidcFlow $flow): RedirectResponse
    {
        $flow->complete($request, $provider, $locale);

        return redirect()->to(app(CustomerAuthReturn::class)->consume($request, $locale));
    }

    public function show(Request $request, string $locale, CustomerAccountPresenter $presenter): Response
    {
        $account = $this->current($request);
        $data = $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:10000']]);

        return $this->render($request, 'customer-account', [
            'botEnabled' => app(CustomerBotLogin::class)->enabled(),
            'emailEnabled' => app(CustomerEmailAuth::class)->enabled(),
            'emailConnected' => DB::table('customer_email_credentials')->where('customer_account_id', $account->id)->exists(),
            'botConnected' => DB::table('customer_bot_account_identities')->where('customer_account_id', $account->id)->exists(),
            'account' => $presenter->account($account, $locale, (int) ($data['page'] ?? 1)), 'providers' => $this->providers($locale),
        ]);
    }

    public function claim(Request $request, string $locale, string $reference, CustomerBookingAccess $access): RedirectResponse
    {
        $account = $this->current($request);
        $owner = $request->session()->get('website_owner');
        abort_unless(is_string($owner) && $owner !== '', 404);
        $access->claim($account, $reference, hash('sha256', $owner));

        return redirect()->to('/'.$locale.'/account');
    }

    public function logout(Request $request, string $locale): RedirectResponse
    {
        $this->current($request);
        Auth::guard('customer_web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->to('/'.$locale.'/account/login');
    }

    public function revoke(Request $request, string $locale): RedirectResponse
    {
        $account = $this->current($request);
        DB::transaction(function () use ($account): void {
            $current = app(CustomerIdentityService::class)->active($account->id, true);
            $current->forceFill(['session_version' => $current->session_version + 1])->save();
        });

        return $this->logout($request, $locale);
    }

    private function current(Request $request): CustomerAccount
    {
        app(CustomerAuthContext::class)->assertWebsite($request);
        $account = Auth::guard('customer_web')->user();
        if (! $account instanceof CustomerAccount || ! $account->is_active
            || $account->session_version !== (int) $request->session()->get('customer_session_version', -1)) {
            throw new CustomerAuthException('customer_sign_in_required', 401);
        }

        return $account;
    }

    /** @return list<array<string,mixed>> */
    private function providers(string $locale): array
    {
        return array_map(fn (string $provider): array => ['id' => $provider,
            'enabled' => app(OidcProviderCatalog::class)->enabled($provider),
            'start_url' => '/'.$locale.'/auth/'.$provider, 'link_url' => '/'.$locale.'/account/link/'.$provider], ['google', 'telegram']);
    }

    /** @param array<string,mixed> $data */
    private function render(Request $request, string $view, array $data): Response
    {
        $locale = (string) $request->route('locale');
        $data['accountLinks'] = ['login' => '/'.$locale.'/account/login', 'account' => '/'.$locale.'/account',
            'logout' => '/'.$locale.'/account/logout', 'revoke' => '/'.$locale.'/account/sessions/revoke'];
        if ($request->expectsJson() || ! view()->exists('website.'.$view)) {
            return new JsonResponse($data);
        }

        return app(WebsiteController::class)->customerPage($request, $view, $data);
    }
}
