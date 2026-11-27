<?php

namespace App\Http\Controllers\Auth;

use App\Events\User\UserLoggedIn;
use App\Events\User\UserLoggedOut;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): View
    {
        return view('auth.login');
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        UserLoggedIn::dispatch($request->user());

        // „Als Fahrer anmelden": ein Admin mit Fahrerrolle will direkt in die
        // Fahreransicht. Wer kein Fahrer ist, landet wie bisher im Dashboard.
        if ($request->input('as') === 'driver' && $request->user()->isDriver()) {
            return redirect()->route('driver.home');
        }

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();

        Auth::guard('web')->logoutCurrentDevice();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        UserLoggedOut::dispatch($user);

        return redirect('/');
    }
}
