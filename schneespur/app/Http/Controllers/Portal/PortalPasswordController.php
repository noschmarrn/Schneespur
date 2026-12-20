<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Mail\PortalPasswordResetMail;
use App\Models\Customer;
use App\Services\NotificationLogService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PortalPasswordController extends Controller
{
    public function request(): View
    {
        return view('portal.auth.forgot-password');
    }

    /** Die Antwort ist immer dieselbe, sonst verriete sie, wer Kunde ist. */
    public function email(Request $request): RedirectResponse
    {
        $request->validate(['email' => ['required', 'string', 'email']]);
        $this->throttle($request);

        $credentials = ['portal_enabled' => true] + Customer::portalCredentials($request->input('email'));

        // Erst nach der Antwort: auch die Dauer des Mailversands soll nichts verraten.
        defer(function () use ($credentials) {
            try {
                Password::broker('customers')->sendResetLink($credentials, $this->sendLink(...));
            } catch (\Throwable $e) {
                Log::error('Portal password reset failed', ['error' => $e->getMessage()]);
            }
        });

        return back()->with('status', __('portal.reset_sent'));
    }

    public function reset(Request $request, string $token): View
    {
        return view('portal.auth.reset-password', ['token' => $token, 'email' => (string) $request->string('email')]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);
        $this->throttle($request);

        $status = Password::broker('customers')->reset(
            $request->only('token', 'password') + ['portal_enabled' => true] + Customer::portalCredentials($request->input('email')),
            // Andere Sitzungen beendet AuthenticateSession über den neuen Passwort-Hash.
            fn (Customer $customer, string $password) => $customer->forceFill([
                'password' => $password,
                'remember_token' => Str::random(60),
            ])->save(),
        );

        if ($status !== Password::PASSWORD_RESET) {
            return back()->withInput($request->only('email'))->withErrors(['email' => __('portal.reset_invalid')]);
        }

        if (Auth::guard('customer')->check()) {
            Auth::guard('customer')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return redirect()->route('portal.login')->with('status', __('portal.reset_done'));
    }

    private function sendLink(Customer $customer, string $token): void
    {
        $log = app(NotificationLogService::class);

        try {
            Mail::to($customer->email)->send(new PortalPasswordResetMail(
                $customer,
                mail_route('portal.password.reset', ['token' => $token, 'email' => $customer->email]),
            ));
        } catch (\Throwable $e) {
            // Ohne Mail kennt niemand den Token; er würde nur den nächsten Versuch eine Minute sperren.
            Password::broker('customers')->deleteToken($customer);
            Log::error('Portal password reset mail failed', ['customer_id' => $customer->id, 'error' => $e->getMessage()]);
            $log->logFailedForCustomer($customer, 'portal_password_reset', $customer->email, $e->getMessage());

            return;
        }

        $log->logSentForCustomer($customer, 'portal_password_reset', $customer->email);
    }

    private function throttle(Request $request): void
    {
        $key = 'portal-password|'.Str::transliterate(Str::lower($request->input('email')).'|'.$request->ip());

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([
                'email' => __('auth.throttle', ['seconds' => RateLimiter::availableIn($key)]),
            ]);
        }

        RateLimiter::hit($key);
    }
}
