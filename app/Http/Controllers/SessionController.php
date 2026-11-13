<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class SessionController extends Controller
{
    /** Show sign-in to guests, or route an authenticated user to their workspace. */
    public function create(Request $request): Response|RedirectResponse
    {
        return $request->user() ? redirect()->route('workspace') : Inertia::render('Login');
    }

    /** Authenticate validated credentials and rotate the session identifier. */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();
        $request->session()->regenerate();

        return redirect()->route('workspace');
    }

    /** End authentication and invalidate the session and CSRF token. */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
