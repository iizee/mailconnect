<?php

use App\Exceptions\MailcowCredentialException;
use App\Mcp\OAuth\ConnectorOAuth;
use App\Mcp\OAuth\ResourceAccessToken;
use App\Models\AppSetting;
use App\Models\Domain;
use App\Models\Mailbox;
use App\Models\User;
use App\Services\MailboxSmtp;
use App\Services\MailcowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Bridge\AccessTokenRepository;
use Laravel\Passport\Bridge\ClientRepository as OAuthClientRepository;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\CryptKey;
use phpseclib4\Crypt\RSA;
use Tests\TestCase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    $key = RSA::createKey(2048);
    config([
        'app.url' => 'http://localhost',
        'passport.private_key' => (string) $key,
        'passport.public_key' => (string) $key->getPublicKey(),
    ]);
    $this->callback = 'https://chatgpt.com/connector/oauth/test-connection';
    $this->client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('ChatGPT', [$this->callback], confidential: false);
    config(['mcp.client_id' => $this->client->id]);
    $this->verifier = str_repeat('a', 64);
    $this->resource = 'http://localhost/mcp';
});

function mcpAuthorizationUrl(TestCase $test, array $overrides = []): string
{
    $query = array_replace([
        'client_id' => $test->client->id,
        'redirect_uri' => $test->callback,
        'response_type' => 'code',
        'scope' => 'mcp:use',
        'state' => 'client-state',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $test->verifier, true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
        'resource' => $test->resource,
    ], $overrides);
    ksort($query);

    return '/oauth/authorize?'.http_build_query($query);
}

function mcpApprove(TestCase $test, User $admin): string
{
    $test->actingAs($admin, 'web')->get(mcpAuthorizationUrl($test))
        ->assertOk()->assertSeeText('Allow ChatGPT')->assertSeeText($admin->name);
    $response = $test->post('/oauth/authorize', ['auth_token' => session('authToken')])->assertRedirect();
    parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
    expect($query['state'])->toBe('client-state');

    return $query['code'];
}

function mcpExchange(TestCase $test, string $code, array $overrides = []): TestResponse
{
    return $test->post('/oauth/token', array_replace([
        'grant_type' => 'authorization_code',
        'client_id' => $test->client->id,
        'redirect_uri' => $test->callback,
        'code' => $code,
        'code_verifier' => $test->verifier,
        'resource' => $test->resource,
    ], $overrides), ['Accept' => 'application/json']);
}

function mcpRefresh(TestCase $test, string $token): TestResponse
{
    return $test->post('/oauth/token', [
        'grant_type' => 'refresh_token',
        'client_id' => $test->client->id,
        'refresh_token' => $token,
        'resource' => $test->resource,
    ], ['Accept' => 'application/json']);
}

function mcpRequest(TestCase $test, string $method, array $params = [], ?string $bearer = null): TestResponse
{
    auth()->guard('api')->forgetUser();
    $headers = [
        'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => '2025-11-25',
    ];
    if ($bearer !== null) {
        $headers['Authorization'] = 'Bearer '.$bearer;
    }

    return $test->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => $method,
        'params' => (object) $params,
    ], $headers);
}

test('discovery advertises the canonical MCP resource and Passport code flow', function () {
    foreach (['/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/mcp'] as $path) {
        $this->getJson($path)->assertExactJson([
            'resource' => $this->resource,
            'authorization_servers' => ['http://localhost'],
            'scopes_supported' => ['mcp:use'],
            'bearer_methods_supported' => ['header'],
        ]);
    }
    $this->getJson('/.well-known/oauth-authorization-server')
        ->assertJsonPath('issuer', 'http://localhost')
        ->assertJsonPath('code_challenge_methods_supported', ['S256'])
        ->assertJsonPath('grant_types_supported', ['authorization_code', 'refresh_token'])
        ->assertJsonMissingPath('registration_endpoint');
    $this->postJson('/oauth/register')->assertNotFound();
});

test('a guest signs in and can explicitly deny the OAuth request', function () {
    $admin = User::factory()->create();
    $url = mcpAuthorizationUrl($this);
    $this->get($url)->assertRedirect('/login');
    $this->post('/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect(url($url));
    $this->post('/oauth/authorize', ['auth_token' => 'missing-grant'])->assertForbidden();
    $this->withoutVite()->get($url)->assertOk();
    $response = $this->delete('/oauth/authorize', ['auth_token' => session('authToken')])->assertRedirect();
    expect($response->headers->get('Location'))->toStartWith($this->callback.'?')->toContain('error=access_denied');
    expect(Passport::authCode()->count())->toBe(0);
});

test('OAuth rejects incorrect client redirect PKCE and resource parameters', function () {
    foreach ([
        ['client_id' => 'unapproved'],
        ['redirect_uri' => 'https://chatgpt.com/connector/oauth/different'],
        ['code_challenge_method' => 'plain'],
        ['code_challenge' => ''],
        ['resource' => 'https://different.example/mcp'],
        ['scope' => 'other'],
    ] as $overrides) {
        $this->getJson(mcpAuthorizationUrl($this, $overrides))->assertBadRequest();
    }
});

test('OAuth grants identify the right administrator and authorize MCP tools and UI', function () {
    $admin = User::factory()->create();
    $code = mcpApprove($this, $admin);
    $this->withoutVite()->get(mcpAuthorizationUrl($this))->assertOk()->assertSeeText('Allow ChatGPT');
    mcpExchange($this, $code, ['code_verifier' => str_repeat('b', 64)])->assertBadRequest();
    mcpExchange($this, $code, ['resource' => 'https://another.example/mcp'])->assertBadRequest()->assertJsonPath('error', 'invalid_target');
    $token = mcpExchange($this, $code)->assertOk()->json('access_token');
    mcpExchange($this, $code)->assertBadRequest();

    mcpRequest($this, 'initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'Pest MCP client', 'version' => '1']])
        ->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="http://localhost/.well-known/oauth-protected-resource/mcp", scope="mcp:use"');
    mcpRequest($this, 'initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'Pest MCP client', 'version' => '1']], $token)
        ->assertOk()->assertJsonPath('result.serverInfo.name', 'Zaksys Mail Connect')
        ->assertJsonPath('result.serverInfo.version', '0.2.2');
    mcpRequest($this, 'tools/list', bearer: $token)->assertOk()
        ->assertJsonCount(13, 'result.tools')
        ->assertJsonPath('result.tools.0.securitySchemes.0.scopes', ['mcp:use'])
        ->assertJsonPath('result.tools.0._meta.securitySchemes.0.type', 'oauth2')
        ->assertJsonPath('result.tools.1._meta.ui.resourceUri', 'ui://zaksys/admin-settings-v3.html');
    $profile = mcpRequest($this, 'tools/call', ['name' => 'get_admin_profile'], $token)->assertOk();
    expect($profile->json('result.structuredContent'))->toBe(['displayName' => $admin->name]);
    $profile->assertDontSee($admin->email)->assertDontSee($token);
    Http::preventStrayRequests();
    config(['services.mailcow.url' => null]);
    mcpRequest($this, 'tools/call', ['name' => 'open_admin_settings'], $token)->assertOk()
        ->assertJsonPath('result.structuredContent.displayName', $admin->name)
        ->assertJsonPath('result._meta.ui.resourceUri', 'ui://zaksys/admin-settings-v3.html');
    mcpRequest($this, 'resources/list', bearer: $token)->assertOk()
        ->assertJsonPath('result.resources.0.uri', 'ui://zaksys/admin-settings-v3.html');
    mcpRequest($this, 'resources/read', ['uri' => 'ui://zaksys/admin-settings-v3.html'])->assertUnauthorized();
    $otherAdmin = User::factory()->create();
    $otherToken = mcpExchange($this, mcpApprove($this, $otherAdmin))->assertOk()->json('access_token');
    mcpRequest($this, 'tools/call', ['name' => 'get_admin_profile'], $otherToken)
        ->assertJsonPath('result.structuredContent.displayName', $otherAdmin->name);
});

test('administrators refresh Mailcow and share audited local access settings through MCP', function () {
    $admin = User::factory()->create();
    $token = mcpExchange($this, mcpApprove($this, $admin))->assertOk()->json('access_token');
    $otherAdmin = User::factory()->create();
    $otherToken = mcpExchange($this, mcpApprove($this, $otherAdmin))->assertOk()->json('access_token');
    config(['services.mailcow.url' => 'https://mail.example.test/api/v1', 'services.mailcow.key' => 'fixture-api-key']);
    Mail::fake();
    Http::preventStrayRequests();
    $this->partialMock(MailcowService::class)->shouldReceive('verifySource')->twice()
        ->andThrow(new MailcowCredentialException('Mailcow denied credential access.', true));
    Http::fake([
        'https://mail.example.test/api/v1/get/domain/all' => Http::response([
            ['domain_name' => 'Zulu.test', 'active' => 0],
            ['domain_name' => 'Alpha.test', 'active_int' => '1', 'mboxes_in_domain' => '3'],
        ]),
        'https://mail.example.test/api/v1/get/mailbox/all' => Http::response([
            ['username' => 'Zulu@Alpha.test', 'domain' => 'alpha.test', 'active' => '1', 'password' => 'fixture-secret', 'aliases' => ['alias@alpha.test']],
            ['username' => 'Able@Alpha.test', 'domain' => 'alpha.test', 'active' => 1],
            ['username' => 'able@alpha.test', 'domain' => 'alpha.test', 'active' => true],
            ['username' => 'off@alpha.test', 'domain' => 'alpha.test', 'active' => 0],
            ['username' => 'zz@zulu.test', 'domain' => 'zulu.test', 'active' => 1],
        ]),
    ]);
    $call = fn (string $name, array $arguments = [], ?string $bearer = null) => mcpRequest(
        $this, 'tools/call', ['name' => $name, 'arguments' => (object) $arguments], $bearer ?? $token,
    )->assertOk();

    mcpRequest($this, 'tools/call', ['name' => 'refresh_mailcow_inventory'])->assertUnauthorized();
    $tools = mcpRequest($this, 'tools/list', bearer: $token)->assertOk()->json('result.tools');
    $tools = array_column($tools, null, 'name');
    expect($tools['list_mailboxes']['_meta']['ui']['visibility'])->toBe(['app'])
        ->and($tools['list_mailboxes']['annotations']['readOnlyHint'])->toBeTrue()
        ->and($tools['refresh_mailcow_inventory']['annotations']['readOnlyHint'])->toBeFalse()
        ->and($tools['open_admin_settings']['annotations']['openWorldHint'])->toBeTrue()
        ->and($tools['set_mailbox_access']['inputSchema']['properties']['enabled']['type'])->toBe('boolean');
    Http::assertNothingSent();
    $call('open_admin_settings')
        ->assertJsonPath('result.structuredContent.inventory.status', 'fresh')
        ->assertJsonPath('result.structuredContent.mailbox_count', 4)
        ->assertDontSee('fixture-api-key')->assertDontSee('fixture-secret');
    $domainList = $call('list_domains')->json('result.structuredContent.domains');
    expect(array_column($domainList, 'name'))->toBe(['alpha.test', 'zulu.test']);
    $domain = $domainList[0]['id'];
    $call('set_domain_access', ['id' => $domain, 'enabled' => true])
        ->assertJsonPath('result.isError', true)
        ->assertSee('Reopen administration settings to load the current version');
    expect(Domain::query()->findOrFail($domain)->ai_enabled)->toBeFalse();
    $domainChange = fn (int $id, bool $enabled): array => [
        'id' => $id, 'enabled' => $enabled, 'revision' => Domain::query()->findOrFail($id)->access_revision,
    ];
    $mailboxChange = fn (int $id, bool $enabled): array => [
        'id' => $id, 'enabled' => $enabled, 'revision' => Mailbox::query()->find($id)?->accessVersion() ?? '0:0',
        'acl_confirmed' => $enabled,
    ];
    $call('set_domain_access', $domainChange($domainList[1]['id'], true))
        ->assertJsonPath('result.isError', true);
    $mailboxes = $call('list_mailboxes', ['domain_id' => $domain])->json('result.structuredContent.mailboxes');
    expect(array_column($mailboxes, 'email'))->toBe(['able@alpha.test', 'off@alpha.test', 'zulu@alpha.test'])
        ->and(array_column($mailboxes, 'ai_enabled'))->toBe([false, false, false]);
    [$able, $off, $zulu] = array_column($mailboxes, 'id');
    $call('list_mailboxes', ['search' => 'ZuLU', 'limit' => 1])
        ->assertJsonPath('result.structuredContent.mailboxes.0.id', $zulu);
    $call('list_mailboxes', ['search' => '%'])
        ->assertJsonPath('result.structuredContent.mailboxes', []);
    $call('list_mailboxes', ['limit' => 1, 'page' => 2])
        ->assertJsonPath('result.structuredContent.mailboxes.0.id', $off);
    $call('list_mailboxes', ['limit' => 101])->assertJsonPath('result.isError', true);
    $call('set_mailbox_access', $mailboxChange($able, true))->assertJsonPath('result.isError', true);
    $call('set_domain_access', ['id' => $domain, 'enabled' => '1'])->assertJsonPath('result.isError', true);
    $stale = $mailboxChange($able, true);
    $call('set_domain_access', $domainChange($domain, true))->assertJsonPath('result.structuredContent.domain.ai_enabled', true);
    $call('set_mailbox_access', $stale)->assertJsonPath('result.isError', true)->assertSee('Reload settings');
    $call('set_mailbox_access', $mailboxChange($off, true))->assertJsonPath('result.isError', true);
    $call('set_mailbox_access', $mailboxChange(999, true))->assertJsonPath('result.isError', true);
    $call('set_mailbox_access', [...$mailboxChange($able, true), 'acl_confirmed' => false])->assertJsonPath('result.isError', true);
    $call('set_mailbox_access', $mailboxChange($able, true))->assertJsonPath('result.structuredContent.mailbox.credential_status', 'blocked');
    $call('set_mailbox_access', $mailboxChange($zulu, true));
    $call('set_domain_access', $domainChange($domain, false), $otherToken);
    $call('list_mailboxes', ['search' => 'ABLE'])
        ->assertJsonPath('result.structuredContent.mailboxes.0.ai_enabled', true)
        ->assertJsonPath('result.structuredContent.mailboxes.0.effective_access', false);
    $call('set_domain_access', $domainChange($domain, true), $otherToken);
    $call('set_mailbox_access', $mailboxChange($zulu, false), $otherToken);
    $call('refresh_mailcow_inventory')->assertJsonPath('result.structuredContent.inventory.status', 'fresh');
    expect(array_column($call('list_mailboxes')->json('result.structuredContent.mailboxes'), 'effective_access'))
        ->toBe([false, false, false, false]);
    $call('update_global_settings', ['notification_email' => 'invalid'])->assertJsonPath('result.isError', true);
    $call('update_global_settings')->assertJsonPath('result.isError', true);
    $call('update_global_settings', ['notification_email' => 'Ops@example.test'])
        ->assertJsonPath('result.structuredContent.notification_email', 'Ops@example.test');
    $call('get_global_settings', bearer: $otherToken)
        ->assertJsonPath('result.structuredContent.notification_email', 'Ops@example.test');
    $call('update_global_settings', ['notification_email' => null], $otherToken)
        ->assertJsonPath('result.structuredContent.notification_email', null);
    $this->assertDatabaseHas('access_audit_logs', ['actor_user_id' => $admin->id, 'action' => 'set_mailbox_access', 'target_id' => $able]);
    $this->assertDatabaseHas('access_audit_logs', ['actor_user_id' => $otherAdmin->id, 'action' => 'set_domain_access', 'target_id' => $domain]);
    $this->assertDatabaseHas('access_audit_logs', ['actor_user_id' => $otherAdmin->id, 'action' => 'update_global_settings', 'target_id' => 1]);
    Mail::assertNothingOutgoing();
    Http::assertSentCount(4);
    foreach (Http::recorded() as [$request]) {
        expect($request)->toBeInstanceOf(HttpRequest::class);
        expect($request->method())->toBe('GET');
        expect($request->hasHeader('X-API-Key', 'fixture-api-key'))->toBeTrue();
    }
});

test('failed refresh tool calls expose stale status without upstream error details', function () {
    $admin = User::factory()->create();
    $token = mcpExchange($this, mcpApprove($this, $admin))->assertOk()->json('access_token');
    config(['services.mailcow.url' => 'https://mail.example.test/api/v1', 'services.mailcow.key' => 'fixture-api-key']);
    Http::preventStrayRequests();
    Http::fake([
        'https://mail.example.test/api/v1/get/domain/all' => Http::response([['type' => 'danger', 'msg' => 'fixture-api-key']]),
    ]);

    mcpRequest($this, 'tools/call', ['name' => 'refresh_mailcow_inventory'], $token)->assertOk()
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.structuredContent.inventory.status', 'stale')
        ->assertJsonPath('result.structuredContent.inventory.last_synced_at', null)
        ->assertDontSee('fixture-api-key');
    Http::assertSentCount(1);
});

test('the authenticated UI resource contains the built administration app and MCP bridge', function () {
    $admin = User::factory()->create();
    $token = mcpExchange($this, mcpApprove($this, $admin))->assertOk()->json('access_token');

    $this->withVite();

    $resource = mcpRequest($this, 'resources/read', ['uri' => 'ui://zaksys/admin-settings-v3.html'], $token)->assertOk()
        ->assertJsonPath('result.contents.0.uri', 'ui://zaksys/admin-settings-v3.html')
        ->assertJsonPath('result.contents.0.mimeType', 'text/html;profile=mcp-app');

    expect($resource->json('result.contents.0.text'))
        ->toContain('data-mcp-app', 'Mailbox access', 'update_global_settings', 'ui/initialize', 'ui/notifications/tool-result', 'data:image/svg+xml')
        ->not->toContain($token, $admin->name, 'vite/client', '<script src=', 'data-csrf-token', 'MAILCOW_API_KEY');

    $review = mcpRequest($this, 'resources/read', ['uri' => 'ui://zaksys/email-confirmation-v1.html'], $token)->assertOk();
    expect($review->json('result.contents.0.text'))->toContain('data-email-confirmation', 'Confirm and send', 'ui/notifications/tool-result');
})->skip(fn (): bool => ! is_file(public_path('build-mcp/manifest.json')), 'Build the frontend to verify the production MCP resource.');

test('MCP previews the exact message and the app-only write requires its private confirmation', function () {
    config(['services.mailcow.sending_paused' => false]);
    AppSetting::shared()->forceFill(['inventory_synced_at' => now()])->save();
    $admin = User::factory()->create();
    $token = mcpExchange($this, mcpApprove($this, $admin))->assertOk()->json('access_token');
    $box = Mailbox::factory()->withVerifiedSmtp(25)->for(Domain::factory()->create(['ai_enabled' => true]))->create();
    $mailcow = $this->mock(MailcowService::class);
    $mailcow->shouldReceive('verifySource')->once()->andReturn('mail.example.test');
    $mailcow->shouldReceive('findAppPassword')->once()->andReturn(['id' => 25, 'protocol_only' => true]);
    $this->mock(MailboxSmtp::class)->shouldReceive('submit')->once()->andReturn('sent');

    $tools = mcpRequest($this, 'tools/list', bearer: $token)->assertOk()->json('result.tools');
    $byName = array_column($tools, null, 'name');
    expect($byName['list_sendable_mailboxes']['annotations']['readOnlyHint'])->toBeTrue()
        ->and($byName['prepare_email']['_meta']['ui']['visibility'])->toBe(['model'])
        ->and($byName['send_prepared_email']['_meta']['ui']['visibility'])->toBe(['app'])
        ->and($byName['send_prepared_email']['annotations'])->toMatchArray([
            'readOnlyHint' => false, 'destructiveHint' => true, 'openWorldHint' => true,
        ]);

    $arguments = ['from' => $box->email, 'to' => ['qa@recipient.example.test'], 'subject' => 'Fixture subject', 'body' => "  First line.\nSecond line.  "];
    $prepared = mcpRequest($this, 'tools/call', ['name' => 'prepare_email', 'arguments' => $arguments], $token)->assertOk()
        ->assertJsonPath('result._meta.ui.resourceUri', 'ui://zaksys/email-confirmation-v1.html')
        ->assertJsonPath('result.structuredContent.body', $arguments['body'])
        ->assertJsonPath('result.structuredContent.from', $box->email);
    $reference = $prepared->json('result.structuredContent.action_reference');
    $confirmation = $prepared->json('result._meta.confirmation');
    expect($confirmation)->toBeString()->toHaveLength(64)
        ->and(json_encode($prepared->json('result.structuredContent')))->not->toContain($confirmation)
        ->and(json_encode($prepared->json('result.content')))->not->toContain($confirmation);

    $call = fn (array $arguments, ?string $bearer = null) => mcpRequest($this, 'tools/call', [
        'name' => 'send_prepared_email', 'arguments' => ['action_reference' => $reference, ...$arguments],
    ], $bearer);
    $call(['confirmation' => $confirmation])->assertUnauthorized();
    $call(['confirmed' => true], $token)->assertOk()->assertJsonPath('result.isError', true);
    $call(['confirmation' => str_repeat('0', 64)], $token)->assertOk()->assertJsonPath('result.isError', true);
    $call(['confirmation' => $confirmation], $token)->assertOk()->assertJsonPath('result.structuredContent.status', 'sent')->assertDontSee($confirmation);
    $call(['confirmation' => $confirmation], $token)->assertOk()->assertJsonPath('result.structuredContent.status', 'sent');
});

test('a token missing the MCP scope gets the appropriate transport or tool challenge', function () {
    $admin = User::factory()->create();
    $client = app(OAuthClientRepository::class)->getClientEntity($this->client->id);
    $token = new ResourceAccessToken((string) $admin->id, [], $client);
    $token->setIdentifier(str_repeat('1', 80));
    $token->setExpiryDateTime(new DateTimeImmutable('+10 minutes'));
    $token->setPrivateKey(new CryptKey(config('passport.private_key'), null, false));
    app(AccessTokenRepository::class)->persistNewAccessToken($token);

    mcpRequest($this, 'resources/read', ['uri' => 'ui://zaksys/admin-settings-v3.html'], $token->toString())
        ->assertForbidden()->assertHeader('WWW-Authenticate', ConnectorOAuth::challenge().', error="insufficient_scope", error_description="Authorize MCP access to continue"');
    $tool = mcpRequest($this, 'tools/call', ['name' => 'get_admin_profile'], $token->toString())->assertOk()
        ->assertJsonPath('result.isError', true)->assertJsonMissingPath('result.structuredContent');
    expect($tool->json('result._meta')['mcp/www_authenticate'][0])->toContain('insufficient_scope');
});

test('refresh rotates grants and inactive, expired, revoked and wrong-audience access is denied', function () {
    Http::preventStrayRequests();
    Http::fake();
    $write = ['name' => 'set_mailbox_access', 'arguments' => ['id' => 1, 'enabled' => true, 'revision' => '0:0', 'acl_confirmed' => true]];
    mcpRequest($this, 'tools/call', $write)->assertUnauthorized();
    $admin = User::factory()->create();
    $tokens = mcpExchange($this, mcpApprove($this, $admin))->assertOk()->json();
    $newTokens = mcpRefresh($this, $tokens['refresh_token'])->assertOk()->json();
    mcpRefresh($this, $tokens['refresh_token'])->assertBadRequest();
    mcpRequest($this, 'tools/list', bearer: $tokens['access_token'])->assertUnauthorized();
    mcpRequest($this, 'tools/list', bearer: 'invalid')->assertUnauthorized();
    config(['app.url' => 'http://elsewhere.example']);
    mcpRequest($this, 'tools/list', bearer: $newTokens['access_token'])->assertUnauthorized();
    $this->app->forgetInstance(AuthorizationServer::class);
    app('router')->getRoutes()->getByName('passport.token')->flushController();
    $this->resource = 'http://elsewhere.example/mcp';
    mcpRefresh($this, $newTokens['refresh_token'])->assertBadRequest();
    config(['app.url' => 'http://localhost']);
    $this->resource = 'http://localhost/mcp';
    $this->app->forgetInstance(AuthorizationServer::class);
    app('router')->getRoutes()->getByName('passport.token')->flushController();

    $admin->forceFill(['is_active' => false])->save();
    mcpRequest($this, 'tools/list', bearer: $newTokens['access_token'])->assertForbidden();
    mcpRequest($this, 'tools/call', $write, $newTokens['access_token'])->assertForbidden();
    mcpRefresh($this, $newTokens['refresh_token'])->assertBadRequest();
    $this->actingAs($admin, 'web')->get(mcpAuthorizationUrl($this))->assertForbidden();
    $admin->forceFill(['is_active' => true])->save();

    $this->artisan('mcp:revoke', ['admin' => $admin->id])->assertSuccessful();
    mcpRequest($this, 'tools/list', bearer: $newTokens['access_token'])->assertUnauthorized();
    mcpRequest($this, 'tools/call', $write, $newTokens['access_token'])->assertUnauthorized();
    Http::assertNothingSent();
    mcpRefresh($this, $newTokens['refresh_token'])->assertBadRequest();

    Passport::tokensExpireIn(new DateInterval('PT0S'));
    $this->app->forgetInstance(AuthorizationServer::class);
    app('router')->getRoutes()->getByName('passport.token')->flushController();
    app('router')->getRoutes()->getByName('passport.authorizations.approve')->flushController();
    $expired = mcpExchange($this, mcpApprove($this, $admin))->assertOk()->json('access_token');
    mcpRequest($this, 'tools/list', bearer: $expired)->assertUnauthorized();
});
