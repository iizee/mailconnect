<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthenticatedSessionController extends Controller
{
    public function create(): Response
    {
        return response()->view('auth.login')->header('Cache-Control', 'no-store');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email', 'max:254'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $credentials['email'] = Str::lower($credentials['email']);

        if (! Auth::attempt([...$credentials, 'is_active' => true])) {
            Log::notice('Administrator sign-in rejected.');

            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        $request->session()->regenerate();

        Log::info('Administrator signed in.', ['user_id' => Auth::id()]);

        return redirect()->intended(route('dashboard'));
    }

    public function dashboard(Request $request): Response|RedirectResponse
    {
        if (Gate::denies('active-admin')) {
            return $this->destroy($request)->withErrors(['email' => __('auth.failed')]);
        }

        return response()->view('auth.dashboard')->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $userId = Auth::id();

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        Log::info('Administrator signed out.', ['user_id' => $userId]);

        return redirect()->route('login');
    }
}
