<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateOwntracks
{
    public function handle(Request $request, Closure $next): Response
    {
        $username = $request->getUser();
        $password = $request->getPassword();

        if ($username === null || $password === null) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        // Nur Fehlversuche zählen: OwnTracks schickt nach einem Funkloch viele
        // gepufferte Punkte auf einmal, die dürfen nie gedrosselt werden.
        $throttleKey = 'owntracks-auth|'.$request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, 10)) {
            return response()->json(['error' => 'Too Many Attempts'], 429);
        }

        $user = User::where('owntracks_username', $username)->first();

        if (! $user || ! Hash::check($password, $user->owntracks_password_hash)) {
            RateLimiter::hit($throttleKey, 60);

            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $request->setUserResolver(fn () => $user);

        return $next($request);
    }
}
