<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Auth\Recaller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class PasswordController extends Controller
{
    /**
     * Update the user's password.
     */
    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validateWithBag('updatePassword', [
            'current_password' => ['required', 'current_password'],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        $user = $request->user();
        $guard = Auth::guard('web');
        $recaller = new Recaller((string) $request->cookie($guard->getRecallerName()));
        $remembered = $recaller->valid()
            && $recaller->id() === (string) $user->id
            && hash_equals((string) $user->remember_token, $recaller->token());

        // Das Modell wechselt dabei das Merk-Token, alle Merk-Cookies sind damit ungültig.
        $user->forceFill([
            'password' => Hash::make($validated['password']),
            'password_set_by_admin' => false,
        ])->save();

        // Nur das eigene Gerät bekommt ein neues, und nur, wenn es eines hatte.
        if ($remembered) {
            $guard->login($user, true);
        }
        $request->session()->regenerate(true);

        return back()->with('status', 'password-updated');
    }
}
