<?php

use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia as Assert;

/** Show a working sign-in page before any authenticated data is loaded. */
it('shows sign-in to guests', function (): void {
    $this->get(route('login'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Login')->where('auth.user', null));
});

/** Verify all seeded roles can authenticate and reach their intended workspace. */
it('authenticates accounts and redirects to the appropriate workspace', function (string $role, string $destination): void {
    $user = User::factory()->create(['role' => $role]);

    $this->post(route('login-store'), ['email' => strtoupper($user->email), 'password' => 'password'])->assertRedirect(route('workspace'));

    $this->assertAuthenticatedAs($user);
    $response = $this->get(route('workspace'));
    if ($destination === 'chat') {
        $response->assertOk()->assertInertia(fn (Assert $page) => $page->component('Welcome')->where('view', 'chat')->where('auth.user.id', $user->id)->missing('auth.user.password'));
    } else {
        $response->assertRedirect(route($destination));
    }
})->with([
    'student' => ['student', 'chat'],
    'support employee' => ['support_agent', 'support-tickets'],
    'administrator' => ['admin', 'support-tickets'],
]);

/** Reject a wrong password without authenticating the account. */
it('rejects invalid credentials with a generic message', function (): void {
    $user = User::factory()->create();

    $this->from(route('login'))->post(route('login-store'), ['email' => $user->email, 'password' => 'wrong-password'])->assertRedirect(route('login'))->assertSessionHasErrors(['email' => __('auth.failed')]);

    $this->assertGuest();
});

/** Validate required login fields before attempting authentication. */
it('requires valid sign-in fields', function (): void {
    $this->post(route('login-store'), [])->assertSessionHasErrors(['email', 'password']);

    $this->assertGuest();
});

/** Limit failed attempts by account and client address. */
it('throttles repeated failed sign-in attempts', function (): void {
    $this->freezeTime();
    $email = 'limited@example.test';
    RateLimiter::clear($email.'|127.0.0.1');
    foreach (range(1, 5) as $attempt) {
        $this->post(route('login-store'), ['email' => $email, 'password' => 'wrong'])->assertSessionHasErrors('email');
    }

    $this->post(route('login-store'), ['email' => $email, 'password' => 'wrong'])->assertSessionHasErrors(['email' => 'Too many sign-in attempts. Please try again in 60 seconds.']);

    $this->assertGuest();
});

/** Clear private session state and require sign-in after logout. */
it('signs out and invalidates the authenticated session', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->withSession(['private_marker' => 'secret'])->post(route('logout'))->assertRedirect(route('login'))->assertSessionMissing('private_marker');

    $this->assertGuest();
    $this->get(route('workspace'))->assertRedirect(route('login'));
});

/** Reject guest access to protected workspaces and ticket resources. */
it('requires authentication for protected pages', function (string $route): void {
    $this->get(route($route, str_ends_with($route, '-show') ? ['ticket' => 1] : []))->assertRedirect(route('login'));
})->with(['workspace', 'my-support-tickets', 'support-tickets', 'my-support-tickets-show', 'support-tickets-show']);

/** Rotate the session identifier after successful authentication while retaining session state. */
it('rotates the session identifier after login', function (): void {
    $user = User::factory()->create();
    $this->withSession(['marker' => 'retained']);
    $oldSessionId = session()->getId();

    $this->post(route('login-store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('workspace'))->assertSessionHas('marker', 'retained');

    expect(session()->getId())->not->toBe($oldSessionId);
    $this->assertAuthenticatedAs($user);
});
