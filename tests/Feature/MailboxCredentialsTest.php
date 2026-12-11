<?php

use App\Exceptions\AccessSettingsException;
use App\Models\AppSetting;
use App\Models\Domain;
use App\Models\Mailbox;
use App\Models\User;
use App\Services\AccessSettings;
use App\Services\ImapAuthentication;
use App\Services\MailboxSmtp;
use App\Services\MailcowInventory;
use App\Services\MailcowService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['services.mailcow.url' => 'https://mail.example.test/api/v1', 'services.mailcow.key' => 'fixture-api-key']);
    Http::preventStrayRequests();
    AppSetting::shared()->forceFill(['inventory_synced_at' => now()])->save();

    $this->admin = User::factory()->create();
    $this->domain = Domain::factory()->create(['name' => 'example.test', 'ai_enabled' => true]);
    $this->mailbox = Mailbox::factory()->for($this->domain)->create(['email' => 'designated@example.test']);

});

function mailboxApproval(AccessSettings $settings, User $admin, Mailbox $mailbox, bool $enabled = true, bool $retryRevocation = false): array
{
    return $settings->setMailbox($admin, $mailbox->id, $enabled, $mailbox->fresh()->accessVersion(), $enabled, $retryRevocation)['mailbox'];
}

function fakeCredentialMailcow(array &$state, ?Closure $onCreate = null, ?Closure $onDelete = null): void
{
    Http::fake(function (Request $request) use (&$state, $onCreate, $onDelete) {
        $path = rawurldecode(parse_url($request->url(), PHP_URL_PATH));
        expect($request->hasHeader('X-API-Key', 'fixture-api-key'))->toBeTrue();

        if (str_starts_with($path, '/api/v1/get/domain/')) {
            return Http::response(['domain_name' => basename($path), 'active' => '1']);
        }
        if (str_starts_with($path, '/api/v1/get/mailbox/')) {
            $mailbox = basename($path);

            return Http::response($state['source'][$mailbox] ?? [
                'username' => $mailbox, 'domain' => Str::after($mailbox, '@'), 'active' => 1,
            ]);
        }
        if (str_starts_with($path, '/api/v1/get/app-passwd/all/')) {
            $rows = array_values(array_filter($state['rows'] ?? [], fn (array $row): bool => $row['mailbox'] === basename($path)));

            return Http::response($rows === [] ? '{}' : $rows);
        }
        if ($path === '/api/v1/add/app-passwd') {
            $requestData = $request->data();
            $smtp = str_starts_with($requestData['app_name'], 'zaksys-connect-smtp-');
            expect($request->method())->toBe('POST')
                ->and($requestData['protocols'])->toBe([$smtp ? 'smtp_access' : 'imap_access'])
                ->and($requestData['app_passwd'])->toBe($requestData['app_passwd2'])
                ->and(strlen($requestData['app_passwd']))->toBe(48);
            if ($onCreate !== null && ($response = $onCreate($request, $state)) !== null) {
                return $response;
            }

            $id = ($state['last_id'] ?? 20) + 1;
            $state['last_id'] = $id;
            $state['password'] = $requestData['app_passwd'];
            $state['rows'][$id] = [
                'id' => (string) $id,
                'name' => $requestData['app_name'],
                'mailbox' => $requestData['username'],
                'password' => '{BLF-CRYPT}'.password_hash($requestData['app_passwd'], PASSWORD_BCRYPT, ['cost' => 4]),
                'active' => '1',
                'imap_access' => $smtp ? '0' : '1',
                'smtp_access' => $smtp || ($state['wide'] ?? false) ? '1' : '0',
                'dav_access' => '0',
                'pop3_access' => '0',
                'sieve_access' => '0',
                'eas_access' => '0',
            ];

            return ($state['create_timeout'] ?? false)
                ? Http::failedConnection('upstream echoed a sensitive password')
                : Http::response([['type' => 'success', 'msg' => 'app_passwd_added', 'log' => $requestData]]);
        }
        if ($path === '/api/v1/delete/app-passwd') {
            expect($request->method())->toBe('POST');
            [$id] = $request->data();
            expect($state['rows'][$id]['name'])->toStartWith('zaksys-connect-');
            if ($onDelete !== null && ($response = $onDelete($id, $state)) !== null) {
                return $response;
            }
            unset($state['rows'][$id]);

            return ($state['delete_timeout'] ?? false)
                ? Http::failedConnection()
                : Http::response([['type' => 'success', 'msg' => ['app_passwd_removed', (string) $id]]]);
        }

        throw new LogicException('Unexpected Mailcow path');
    });
}

test('SMTP authorization uses a separate credential and mailbox and domain revocation respect ownership', function () {
    $state = ['rows' => [99 => ['id' => '99', 'name' => 'user-mail-client', 'mailbox' => $this->mailbox->email]]];
    fakeCredentialMailcow($state);
    $this->mock(ImapAuthentication::class)->shouldReceive('verify')->twice();
    $transport = $this->mock(MailboxSmtp::class);
    $transport->shouldReceive('verify')->times(3);
    $transport->shouldNotReceive('submit');
    $settings = app(AccessSettings::class);
    $otherDomain = Domain::factory()->create(['name' => 'other.example.test', 'ai_enabled' => true]);
    $other = Mailbox::factory()->for($otherDomain)->create();
    $smtp = fn (Mailbox $mailbox, bool $enabled): array => $settings
        ->setMailboxSmtp($this->admin, $mailbox->id, $enabled, $mailbox->fresh()->accessVersion(), $enabled)['mailbox'];

    expect(fn () => $smtp($this->mailbox, true))->toThrow(AccessSettingsException::class, 'Connect the mailbox');
    expect(mailboxApproval($settings, $this->admin, $this->mailbox)['smtp_access'])->toBeFalse();
    mailboxApproval($settings, $this->admin, $other);
    expect($smtp($this->mailbox, true))->toMatchArray(['effective_access' => true, 'smtp_access' => true]);
    expect($smtp($other, true)['smtp_access'])->toBeTrue();
    $current = $this->mailbox->fresh();
    expect($current->smtp_credential_password)->not->toBe($current->credential_password)
        ->and($current->getRawOriginal('smtp_credential_password'))->not->toBe($current->smtp_credential_password)
        ->and($current->toJson())->not->toContain($current->smtp_credential_password, $current->smtp_credential_marker);

    expect($smtp($this->mailbox, false))->toMatchArray(['effective_access' => true, 'smtp_access' => false]);
    expect($state['rows'])->toHaveCount(4);
    $smtp($this->mailbox, true);
    $result = $settings->setDomain($this->admin, $this->domain->id, false, $this->domain->access_revision);

    expect($result['mailboxes'][0])->toMatchArray(['effective_access' => false, 'smtp_access' => false, 'smtp_credential_status' => 'none'])
        ->and($other->fresh()->hasApprovedSmtpAccess(AppSetting::shared()))->toBeTrue()
        ->and(array_keys($state['rows']))->toBe([99, 22, 24]);
});

test('explicit mailbox authorization verifies and encrypts one connector password and revokes it independently', function () {
    $state = ['rows' => [99 => ['id' => '99', 'name' => 'personal', 'mailbox' => $this->mailbox->email, 'password' => 'private-hash']]];
    fakeCredentialMailcow($state);
    $this->mock(ImapAuthentication::class)->shouldReceive('verify')->twice()
        ->with('mail.example.test', Mockery::type('string'), Mockery::type('string'));
    $otherDomain = Domain::factory()->create(['ai_enabled' => true]);
    $otherMailbox = Mailbox::factory()->for($otherDomain)->create();
    $unapproved = Mailbox::factory()->for($this->domain)->create();

    $connected = mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox);
    $credential = $this->mailbox->fresh();
    $password = $state['password'];
    expect($connected)->toMatchArray(['effective_access' => true, 'credential_status' => 'connected', 'allowed_protocols' => ['imap']])
        ->and($credential->getRawOriginal('credential_password'))->not->toBe($password)
        ->and(Crypt::decryptString($credential->getRawOriginal('credential_password')))->toBe($password)
        ->and($credential->toJson())->not->toContain($password, $credential->credential_marker)
        ->and(json_encode($connected))->not->toContain($password, $credential->credential_marker, 'private-hash', 'fixture-api-key');

    mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox);
    mailboxApproval(app(AccessSettings::class), $this->admin, $otherMailbox);
    expect($unapproved->fresh()->hasEffectiveAiAccess())->toBeFalse();
    expect($state['rows'])->toHaveCount(3);

    $disabled = mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox, false);
    expect($disabled)->toMatchArray(['ai_enabled' => false, 'effective_access' => false, 'credential_status' => 'none'])
        ->and(array_keys($state['rows']))->toBe([99, 22])
        ->and($otherMailbox->fresh()->hasEffectiveAiAccess())->toBeTrue()
        ->and($this->mailbox->fresh()->credential_password)->toBeNull();
    $this->assertDatabaseHas('access_audit_logs', ['action' => 'mailbox_credential_result', 'actor_user_id' => $this->admin->id]);
});

test('parent and source gates reject authorization and stale UI revisions cannot change a newer decision', function () {
    $state = [];
    fakeCredentialMailcow($state);
    $this->mock(ImapAuthentication::class)->shouldNotReceive('verify');
    $revision = $this->mailbox->accessVersion();
    app(AccessSettings::class)->setDomain($this->admin, $this->domain->id, false, $this->domain->access_revision);

    expect(fn () => app(AccessSettings::class)->setMailbox($this->admin, $this->mailbox->id, true, $revision, true))->toThrow(AccessSettingsException::class, 'Reload');
    expect(fn () => mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox))->toThrow(AccessSettingsException::class, 'parent domain');
    app(AccessSettings::class)->setDomain($this->admin, $this->domain->id, true, $this->domain->fresh()->access_revision);
    $this->mailbox->update(['source_active' => false]);
    expect(fn () => mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox))->toThrow(AccessSettingsException::class, 'inactive or missing');
    $this->mailbox->update(['present_on_server' => false, 'source_active' => true]);
    expect(fn () => mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox))->toThrow(AccessSettingsException::class, 'inactive or missing');
    Http::assertNothingSent();

    $this->mailbox->update(['present_on_server' => true]);
    $state['source'][$this->mailbox->email] = '{}';
    expect(mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox))
        ->toMatchArray(['credential_status' => 'blocked', 'effective_access' => false]);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
});

test('a domain disable denies all access before remote work and only displayed retained approvals reconnect', function () {
    $state = [];
    $retained = Mailbox::factory()->for($this->domain)->create();
    $new = Mailbox::factory()->for($this->domain)->create();
    fakeCredentialMailcow($state, onDelete: function (): void {
        expect($this->mailbox->fresh()->hasEffectiveAiAccess())->toBeFalse();
    });
    $this->mock(ImapAuthentication::class)->shouldReceive('verify')->times(3);
    mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox);
    mailboxApproval(app(AccessSettings::class), $this->admin, $retained);

    $result = app(AccessSettings::class)->setDomain($this->admin, $this->domain->id, false, $this->domain->access_revision);
    expect($result['domain'])->toMatchArray(['ai_enabled' => false, 'pending_revocations' => 0])
        ->and($state['rows'])->toBe([])
        ->and($retained->fresh()->ai_enabled)->toBeTrue();
    expect(fn () => app(AccessSettings::class)->setDomain($this->admin, $this->domain->id, true, $result['domain']['revision'], [
        ['id' => $new->id, 'revision' => $new->fresh()->accessVersion()],
    ], true))->toThrow(AccessSettingsException::class);

    $result = app(AccessSettings::class)->setDomain($this->admin, $this->domain->id, true, $result['domain']['revision'], [
        ['id' => $this->mailbox->id, 'revision' => $this->mailbox->fresh()->accessVersion()],
    ], true);
    expect($result['mailboxes'][0]['effective_access'])->toBeTrue()
        ->and($retained->fresh()->hasEffectiveAiAccess())->toBeFalse()
        ->and($new->fresh()->ai_enabled)->toBeFalse()
        ->and($state['rows'])->toHaveCount(1);
});

test('overlapping requests cannot duplicate an in-flight credential', function () {
    $state = [];
    fakeCredentialMailcow($state, onCreate: function (): void {
        expect(fn () => mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox))
            ->toThrow(AccessSettingsException::class, 'already running');
    });
    $this->mock(ImapAuthentication::class)->shouldReceive('verify')->once();

    expect(mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox)['effective_access'])->toBeTrue()
        ->and($state['rows'])->toHaveCount(1);
});

test('disabling a domain during create cancels connection and revokes the credential when its ID becomes known', function () {
    $state = [];
    fakeCredentialMailcow($state, onCreate: function (): void {
        $result = app(AccessSettings::class)->setDomain($this->admin, $this->domain->id, false, $this->domain->access_revision);
        expect($result['domain']['pending_revocations'])->toBe(1)
            ->and($result['mailboxes'][0]['effective_access'])->toBeFalse();
    });
    $this->mock(ImapAuthentication::class)->shouldNotReceive('verify');

    expect(mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox))
        ->toMatchArray(['effective_access' => false, 'ai_enabled' => true, 'credential_status' => 'pending_authorization'])
        ->and($state['rows'])->toBe([]);
});

test('a timeout after create or delete is reconciled by ownership without repeating the mutation', function () {
    $state = ['create_timeout' => true, 'delete_timeout' => true];
    $creates = $deletes = 0;
    fakeCredentialMailcow($state, function () use (&$creates): void {
        $creates++;
    }, function () use (&$deletes): void {
        $deletes++;
    });
    $this->mock(ImapAuthentication::class)->shouldReceive('verify')->once();

    expect(mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox)['effective_access'])->toBeTrue();
    expect(mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox, false)['credential_status'])->toBe('none')
        ->and($creates)->toBe(1)
        ->and($deletes)->toBe(1);
});

test('unconfirmed writes are blocked and retry never creates a second credential', function () {
    $state = [];
    $creates = 0;
    fakeCredentialMailcow($state, function () use (&$creates) {
        $creates++;

        return Http::response('invalid fixture-secret');
    });
    $this->mock(ImapAuthentication::class)->shouldNotReceive('verify');

    $result = mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox);
    expect($result)->toMatchArray(['credential_status' => 'blocked', 'effective_access' => false])
        ->and($result['credential_error'])->not->toContain('fixture-secret');
    expect(mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox)['effective_access'])->toBeFalse()
        ->and($creates)->toBe(1);
});

test('Mailcow permission rejections are redacted and can be retried after correction', function () {
    $state = ['denied' => true];
    fakeCredentialMailcow($state, fn (Request $request, array $state) => $state['denied']
        ? Http::response([['type' => 'danger', 'msg' => 'access_denied', 'log' => $request->data()]])
        : null);
    $this->mock(ImapAuthentication::class)->shouldReceive('verify')->once();

    $result = mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox);
    expect($result)->toMatchArray(['credential_status' => 'blocked', 'effective_access' => false])
        ->and($result['credential_error'])->toContain('Mailcow denied')
        ->and($this->mailbox->fresh()->credential_marker)->toBeNull();
    $state['denied'] = false;
    expect(mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox)['effective_access'])->toBeTrue();
});

test('invalid IMAP TLS blocks access while preserving a revocable credential', function () {
    $state = [];
    fakeCredentialMailcow($state);
    $this->partialMock(ImapAuthentication::class)->shouldAllowMockingProtectedMethods()
        ->shouldReceive('connect')->once()->withArgs(function (string $host, $context): bool {
            return $host === 'mail.example.test' && stream_context_get_options($context)['ssl'] === [
                'peer_name' => $host, 'verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false,
            ];
        })->andReturn(false);

    $result = mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox);
    expect($result)->toMatchArray(['credential_status' => 'blocked', 'effective_access' => false])
        ->and($result['credential_error'])->toContain('IMAP TLS verification');
    expect(mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox, false)['credential_status'])->toBe('none');
});

test('revocation refuses an ownership mismatch and retries a pending owned deletion without dropping retained approval', function () {
    $state = ['deny_delete' => true];
    fakeCredentialMailcow($state, onDelete: fn (int $id, array $state) => $state['deny_delete']
        ? Http::response([['type' => 'danger', 'msg' => 'access_denied', 'log' => 'fixture-secret']])
        : null);
    $this->mock(ImapAuthentication::class)->shouldReceive('verify')->once();
    mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox);
    $name = $state['rows'][21]['name'];
    $state['rows'][21]['name'] = 'other-app';
    $result = app(AccessSettings::class)->setDomain($this->admin, $this->domain->id, false, $this->domain->access_revision);
    expect($result['domain']['pending_revocations'])->toBe(1)
        ->and($result['mailboxes'][0]['credential_error'])->toContain('ownership');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/delete/'));

    $state['rows'][21]['name'] = $name;
    expect(mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox, false, true))
        ->toMatchArray(['ai_enabled' => true, 'effective_access' => false, 'credential_status' => 'revocation_pending']);
    $state['deny_delete'] = false;
    expect(mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox, false, true))
        ->toMatchArray(['ai_enabled' => true, 'effective_access' => false, 'credential_status' => 'pending_authorization']);
});

test('an IMAP-only restriction mismatch removes the owned credential without authenticating', function () {
    $state = ['wide' => true];
    fakeCredentialMailcow($state);
    $this->mock(ImapAuthentication::class)->shouldNotReceive('verify');

    expect(mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox))
        ->toMatchArray(['effective_access' => false, 'credential_status' => 'blocked', 'allowed_protocols' => []])
        ->and($state['rows'])->toBe([]);
});

test('the durable marker reconciles a successful create after the final database write fails', function () {
    $state = [];
    fakeCredentialMailcow($state);
    $this->mock(ImapAuthentication::class)->shouldReceive('verify')->once();
    $interrupted = false;
    Event::listen('eloquent.saving: '.Mailbox::class, function (Mailbox $mailbox) use (&$interrupted): void {
        if (! $interrupted && $mailbox->credential_remote_id !== null) {
            $interrupted = true;

            throw new QueryException('sqlite', 'fixture write', [], new RuntimeException('fixture-secret'));
        }
    });

    $blocked = mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox);
    expect($blocked)->toMatchArray(['effective_access' => false, 'credential_status' => 'blocked'])
        ->and($blocked['credential_error'])->not->toContain('fixture-secret')
        ->and($this->mailbox->fresh()->credential_remote_id)->toBeNull()
        ->and($state['rows'])->toHaveCount(1);

    expect(mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox)['effective_access'])->toBeTrue()
        ->and($state['rows'])->toHaveCount(1);
});

test('IMAP verification sends only authentication and logout over its verified transport', function () {
    [$client, $server] = stream_socket_pair(STREAM_PF_INET, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    $password = 'synthetic-fixture-password';
    fwrite($server, "* OK Mailcow IMAP\r\n+ \r\nA1 OK authenticated\r\n");
    stream_set_timeout($server, 1);
    $imap = $this->partialMock(ImapAuthentication::class);
    $imap->shouldAllowMockingProtectedMethods()->shouldReceive('connect')->once()->andReturn($client);

    try {
        $imap->verify('mail.example.test', $this->mailbox->email, $password);

        expect(stream_get_contents($server))->toBe(
            "A1 AUTHENTICATE PLAIN\r\n".base64_encode("\0".$this->mailbox->email."\0".$password)."\r\nA2 LOGOUT\r\n",
        );
    } finally {
        fclose($server);
    }
});

test('a refresh detects recreated accounts and never authorizes new mailboxes', function () {
    $state = [];
    $this->mailbox->update(['source_created' => '2025-02-01 12:00:00']);
    $state['source'][$this->mailbox->email] = [
        'username' => $this->mailbox->email, 'domain' => $this->domain->name, 'active' => 1, 'created' => $this->mailbox->source_created,
    ];
    fakeCredentialMailcow($state);
    $this->mock(ImapAuthentication::class)->shouldReceive('verify')->once();
    mailboxApproval(app(AccessSettings::class), $this->admin, $this->mailbox);
    $mailcow = Mockery::mock(MailcowService::class);
    $mailcow->shouldReceive('snapshot')->once()->andReturn([
        'domains' => [$this->domain->name => true],
        'mailboxes' => [
            $this->mailbox->email => ['domain' => $this->domain->name, 'active' => true, 'created' => '2025-02-02 12:00:00'],
            'new@example.test' => ['domain' => $this->domain->name, 'active' => true, 'created' => '2025-02-02 12:00:00'],
        ],
    ]);

    (new MailcowInventory($mailcow))->refresh($this->admin);

    expect($this->mailbox->fresh())->ai_enabled->toBeFalse()->credential_state->toBe('revocation_pending')
        ->and(Mailbox::query()->where('email', 'new@example.test')->sole()->hasEffectiveAiAccess())->toBeFalse()
        ->and($state['rows'])->toHaveCount(1);
});
