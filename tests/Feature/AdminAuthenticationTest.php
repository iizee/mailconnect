<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('an active administrator signs in and resumes the intended authorization request', function () {
    $admin = User::factory()->create();
    $intended = url('/oauth/authorize?client_id=example&state=opaque');

    $this->withSession(['url.intended' => $intended]);
    $sessionId = session()->getId();

    $this->post('/login', [
        'email' => strtoupper($admin->email),
        'password' => 'password',
        'redirect' => 'https://example.org',
    ])->assertRedirect($intended)->assertSessionMissing('url.intended');

    $this->assertAuthenticatedAs($admin);
    expect(session()->getId())->not->toBe($sessionId);
});

test('direct sign-in opens the dashboard', function () {
    $admin = User::factory()->create();

    $this->post('/login', ['email' => $admin->email, 'password' => 'password'])
        ->assertRedirect('/dashboard');

    $this->withoutVite()->get('/dashboard')->assertOk()
        ->assertSeeText('You are signed in.')
        ->assertSeeText('Sign out')
        ->assertSee('data-pending-submit', false)
        ->assertSeeText('Signing out…');
});

test('signed-in administrators are redirected away from sign-in routes', function () {
    $this->actingAs(User::factory()->create());

    $this->get('/')->assertRedirect('/dashboard');
    $this->get('/login')->assertRedirect('/dashboard');
    $this->post('/login')->assertRedirect('/dashboard');
});

test('guests must sign in to open the dashboard', function () {
    $this->get('/dashboard')->assertRedirect('/login');
});

test('the dashboard signs out an administrator whose account was disabled', function () {
    $admin = User::factory()->create();
    $this->actingAs($admin);

    $admin->forceFill(['is_active' => false])->save();

    $this->get('/dashboard')->assertRedirect('/login');
    $this->assertGuest();
});

test('sign-in validates credentials without flashing the password', function () {
    $this->from('/login')->post('/login', ['email' => 'invalid', 'password' => ''])
        ->assertRedirect('/login')->assertSessionHasErrors(['email', 'password'])
        ->assertSessionMissingInput('password');

    $this->assertGuest();
});

test('invalid credentials and disabled accounts have the same error', function (bool $disabled, string $password) {
    $admin = User::factory()->create(['is_active' => ! $disabled]);

    $this->from('/login')->post('/login', ['email' => $admin->email, 'password' => $password])
        ->assertRedirect('/login')->assertSessionHasErrors(['email' => __('auth.failed')])
        ->assertSessionMissingInput('password');

    $this->assertGuest();
})->with([[false, 'incorrect'], [true, 'password']]);

test('sign-in attempts are throttled across email address casing', function () {
    $admin = User::factory()->create();

    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->post('/login', ['email' => $admin->email, 'password' => 'incorrect'])
            ->assertSessionHasErrors('email');
    }

    $this->post('/login', ['email' => strtoupper($admin->email), 'password' => 'password'])
        ->assertTooManyRequests()->assertHeader('Retry-After');

    $this->assertGuest();
});

test('logout invalidates the session and rotates the csrf token', function () {
    $this->actingAs(User::factory()->create())->withSession(['marker' => true]);
    $sessionId = session()->getId();
    $token = session()->token();

    $this->post('/logout')->assertRedirect('/login')->assertSessionMissing('marker');

    $this->assertGuest();
    expect(session()->getId())->not->toBe($sessionId)
        ->and(session()->token())->not->toBe($token);
});

test('a previously signed in administrator loses protected access when disabled', function () {
    $this->app->detectEnvironment(fn (): string => 'local');
    $admin = User::factory()->create();

    $this->get('/ui-preview')->assertRedirect('/login');
    $this->actingAs($admin)->withoutVite()->get('/ui-preview')
        ->assertOk()
        ->assertSee('id="mcp-ui"', false);

    $admin->forceFill(['is_active' => false])->save();

    $this->get('/ui-preview')->assertForbidden();
});

test('public registration, an admin portal and a public preview are unavailable', function () {
    foreach (['/register', '/admin', '/ui-preview'] as $path) {
        $this->get($path)->assertNotFound();
    }

    $this->post('/register')->assertNotFound();
});
