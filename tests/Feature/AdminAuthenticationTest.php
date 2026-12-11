<?php

use App\Exceptions\MailcowCredentialException;
use App\Models\AppSetting;
use App\Models\Domain;
use App\Models\Mailbox;
use App\Models\User;
use App\Services\MailcowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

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
    $this->actingAs(User::factory()->create())
        ->postJson('/ui-preview/tools/list_domains')->assertNotFound();
});

test('preview tools require an active local session and CSRF protection', function () {
    $this->app->detectEnvironment(fn (): string => 'local');
    $admin = User::factory()->create();
    $endpoint = '/ui-preview/tools/get_global_settings';
    $this->withSession(['_token' => 'fixture-csrf']);

    $this->postJson($endpoint)->assertStatus(419);
    $headers = ['X-CSRF-TOKEN' => 'fixture-csrf'];
    $this->postJson($endpoint, [], $headers)->assertUnauthorized();
    $this->actingAs($admin)->postJson($endpoint, [], $headers)->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('structuredContent.notification_email', null);
    $admin->forceFill(['is_active' => false])->save();
    $this->postJson($endpoint, [], $headers)->assertForbidden();
});

test('local administrators share validated settings and each preview action uses the session actor', function () {
    $this->app->detectEnvironment(fn (): string => 'local');
    $first = User::factory()->create();
    $second = User::factory()->create();
    $domain = Domain::factory()->create();
    $mailbox = Mailbox::factory()->for($domain)->create();
    $this->mock(MailcowService::class)->shouldReceive('verifySource')->once()
        ->andThrow(new MailcowCredentialException('Mailcow denied credential access.', true));
    AppSetting::shared()->forceFill(['inventory_synced_at' => now()])->save();
    $call = fn (string $name, array $arguments = []) => $this->postJson(
        '/ui-preview/tools/'.$name, $arguments, ['X-CSRF-TOKEN' => session()->token()],
    );
    $this->actingAs($first)->withSession(['_token' => 'first-session']);

    $call('open_admin_settings')->assertNotFound();
    $call('set_domain_access', ['id' => $domain->id, 'enabled' => 'true'])->assertUnprocessable();
    $call('set_domain_access', ['id' => $domain->id, 'enabled' => true, 'revision' => $domain->access_revision])->assertOk();
    $call('update_global_settings', ['notification_email' => 'fixture@example.test'])->assertOk();

    $this->actingAs($second)->withSession(['_token' => 'second-session']);
    $call('get_global_settings')->assertJsonPath('structuredContent.notification_email', 'fixture@example.test');
    $call('set_mailbox_access', [
        'id' => $mailbox->id, 'enabled' => true, 'actor_user_id' => $first->id,
        'revision' => $mailbox->fresh()->accessVersion(), 'acl_confirmed' => true,
    ])->assertJsonPath('structuredContent.mailbox.credential_status', 'blocked');
    $call('update_global_settings', ['notification_email' => 'invalid'])->assertUnprocessable();
    $call('list_mailboxes')->assertJsonPath('structuredContent.mailboxes.0.ai_enabled', true)
        ->assertJsonPath('structuredContent.mailboxes.0.effective_access', false);
    $call('update_global_settings', ['notification_email' => null])->assertJsonPath('structuredContent.notification_email', null);

    $this->assertDatabaseHas('access_audit_logs', ['actor_user_id' => $first->id, 'action' => 'set_domain_access']);
    $this->assertDatabaseHas('access_audit_logs', ['actor_user_id' => $second->id, 'action' => 'set_mailbox_access']);
    $this->assertDatabaseHas('access_audit_logs', ['actor_user_id' => $second->id, 'action' => 'update_global_settings']);
});

test('preview refresh reports an outage and preserves the last successful inventory', function () {
    $this->app->detectEnvironment(fn (): string => 'local');
    $this->actingAs(User::factory()->create())->withSession(['_token' => 'fixture-csrf']);
    config(['services.mailcow.url' => 'https://mail.example.test/api/v1', 'services.mailcow.key' => 'fixture-api-key']);
    Http::preventStrayRequests();
    Http::fake([
        'https://mail.example.test/api/v1/get/domain/all' => Http::sequence()
            ->push([['domain_name' => 'fixture.example.test', 'active' => 1]])
            ->push('fixture-api-key', 401),
        'https://mail.example.test/api/v1/get/mailbox/all' => Http::response([]),
    ]);
    $headers = ['X-CSRF-TOKEN' => 'fixture-csrf'];
    $this->postJson('/ui-preview/tools/refresh_mailcow_inventory', [], $headers)
        ->assertJsonPath('structuredContent.inventory.status', 'fresh');
    $this->postJson('/ui-preview/tools/refresh_mailcow_inventory', [], $headers)
        ->assertJsonPath('isError', true)->assertJsonPath('structuredContent.inventory.status', 'stale')
        ->assertDontSee('fixture-api-key');
    $this->postJson('/ui-preview/tools/list_domains', [], $headers)
        ->assertJsonPath('structuredContent.domains.0.name', 'fixture.example.test');
});
