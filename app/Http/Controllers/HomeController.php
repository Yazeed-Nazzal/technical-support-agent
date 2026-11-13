<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class HomeController extends Controller
{
    /** Send staff to the unresolved queue and students to their chat workspace. */
    public function index(Request $request): Response|RedirectResponse
    {
        if (in_array($request->user()->role, ['support_agent', 'admin'], true)) {
            return redirect()->route('support-tickets');
        }

        return Inertia::render('Welcome', ['view' => 'chat']);
    }
}
