<?php

namespace App\Http\Controllers\Website;

use App\Domain\CustomerAuth\Services\CustomerAuthReturn;
use App\Domain\CustomerAuth\Services\CustomerBotLogin;
use App\Domain\CustomerAuth\Services\CustomerEmailAuth;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

class CustomerNativeAuthController extends Controller
{
    public function email(Request $request, string $locale, CustomerEmailAuth $email): RedirectResponse
    {
        $email->assertAvailable($request);
        $data = $request->validate(['email' => ['required', 'string', 'email:rfc', 'max:254'],
            'purpose' => ['required', 'in:register,reset,add_email']]);
        $email->issue($request, $data['email'], $data['purpose'], $locale);

        return redirect('/'.$locale.($data['purpose'] === 'add_email' ? '/account' : '/account/login'))->with('native_auth_notice', 'email_requested');
    }

    public function login(Request $request, string $locale, CustomerEmailAuth $email): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'max:128', $this->passwordBytes()]]);
        $email->login($request, $data['email'], $data['password']);

        return redirect(app(CustomerAuthReturn::class)->consume($request, $locale));
    }

    public function token(Request $request, string $locale, string $token, CustomerEmailAuth $email): Response
    {
        $email->assertAvailable($request);

        return app(WebsiteController::class)->customerPage($request, 'customer-email-password', [
            'tokenValid' => $email->validToken($token), 'passwordAction' => '/'.$locale.'/account/email/token/'.$token,
        ]);
    }

    public function password(Request $request, string $locale, string $token, CustomerEmailAuth $email): RedirectResponse
    {
        $data = $request->validate(['password' => ['required', 'string', 'min:12', 'max:128', 'confirmed', $this->passwordBytes()]]);
        $email->choosePassword($request, $token, $data['password']);
        // Reset also invalidates this browser's old customer principal. Never auto-login.
        $return = app(CustomerAuthReturn::class)->pending($request);
        Auth::guard('customer_web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        app(CustomerAuthReturn::class)->remember($request, $return);

        return redirect('/'.$locale.'/account/login')->with('native_auth_notice', 'password_saved');
    }

    public function botBegin(Request $request, string $locale, CustomerBotLogin $bot): Response
    {
        $link = $request->routeIs('website.customer.bot.link');
        if ($link) {
            app(CustomerAuthReturn::class)->remember($request, '/'.$locale.'/account');
        }

        return app(WebsiteController::class)->customerPage($request, 'customer-bot-login', [
            'botChallenge' => $bot->begin($request, $locale, $link),
            'botPollUrl' => '/'.$locale.'/account/telegram/poll', 'botConsumeUrl' => '/'.$locale.'/account/telegram/consume',
        ]);
    }

    public function botPoll(Request $request, string $locale, CustomerBotLogin $bot): JsonResponse
    {
        return response()->json(['data' => $bot->poll($request)]);
    }

    public function botConsume(Request $request, string $locale, CustomerBotLogin $bot): RedirectResponse
    {
        $bot->consume($request);

        return redirect(app(CustomerAuthReturn::class)->consume($request, $locale));
    }

    private function passwordBytes(): \Closure
    {
        return static function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_string($value) && strlen($value) > 72) {
                $fail(__('customer_auth.password_too_long'));
            }
        };
    }
}
