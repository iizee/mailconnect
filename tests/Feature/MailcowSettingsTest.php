<?php

use App\Exceptions\AccessSettingsException;
use App\Models\AccessAuditLog;
use App\Models\AppSetting;
use App\Models\Domain;
use App\Models\Mailbox;
use App\Models\User;
use App\Services\AccessSettings;
use App\Services\MailcowInventory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['services.mailcow.url' => 'https://mail.example.test/api/v1', 'services.mailcow.key' => 'fixture-api-key']);
    Http::preventStrayRequests();
});

test('a failed or partial inventory marks saved records stale and preserves approvals', function (string $failure, string $error, int $attempts) {
    $admin = User::factory()->create();
    $inventory = app(MailcowInventory::class);
    $settings = app(AccessSettings::class);
    $domains = [['domain_name' => 'example.test', 'active' => '1', 'mboxes_in_domain' => 1]];
    $mailboxes = [['username' => 'person@example.test', 'domain' => 'example.test', 'active' => 1]];

    $mailboxResponses = Http::sequence()->push($mailboxes);
    for ($attempt = 0; $attempt < $attempts; $attempt++) {
        match ($failure) {
            'unauthorized' => $mailboxResponses->push('fixture-api-key', 401),
            'rate limit' => $mailboxResponses->push('fixture-api-key', 429),
            'unreachable' => $mailboxResponses->pushFailedConnection('fixture-api-key'),
            'server error' => $mailboxResponses->push('fixture-api-key', 503),
            'redirect' => $mailboxResponses->push('', 302, ['Location' => 'https://elsewhere.example.test/']),
            'partial status' => $mailboxResponses->push($mailboxes, 206),
            'partial count' => $mailboxResponses->push([]),
            'next page' => $mailboxResponses->push($mailboxes, 200, ['Link' => '</items?page=2>; rel="next"']),
            'unexpected domain' => $mailboxResponses->push([['username' => 'person@outside.test', 'domain' => 'outside.test', 'active' => 1]]),
            'conflicting duplicates' => $mailboxResponses->push([$mailboxes[0], [...$mailboxes[0], 'active' => 0]]),
            'error envelope' => $mailboxResponses->push([['type' => 'danger', 'msg' => 'fixture-api-key']]),
            'error object' => $mailboxResponses->push(['error' => 'fixture-api-key']),
            'malformed JSON' => $mailboxResponses->push('{"username":"fixture-api-key"'),
            'malformed row' => $mailboxResponses->push([['username' => 'person@example.test', 'domain' => 'example.test', 'active' => 'unknown']]),
        };
    }
    Http::fake([
        'https://mail.example.test/api/v1/get/domain/all' => Http::response($domains),
        'https://mail.example.test/api/v1/get/mailbox/all' => $mailboxResponses,
    ]);

    $firstSync = $inventory->refresh($admin);
    $domain = Domain::query()->sole();
    $mailbox = Mailbox::query()->sole();
    $settings->setDomain($admin, $domain->id, true, $domain->access_revision);
    $mailbox->forceFill(['ai_enabled' => true])->save();

    $failedSync = $inventory->refresh($admin);

    expect($failedSync['inventory'])->toBe([
        'status' => 'stale',
        'last_synced_at' => $firstSync['inventory']['last_synced_at'],
        'error' => $error,
    ])->and($failedSync['mailbox_count'])->toBe(1)
        ->and($mailbox->refresh()->ai_enabled)->toBeTrue()
        ->and($mailbox->present_on_server)->toBeTrue()
        ->and($domain->refresh()->ai_enabled)->toBeTrue();
    expect(fn () => $settings->setMailbox($admin, $mailbox->id, true, $mailbox->fresh()->accessVersion(), true))->toThrow(AccessSettingsException::class);
    expect($settings->setMailbox($admin, $mailbox->id, false, $mailbox->fresh()->accessVersion())['mailbox']['ai_enabled'])->toBeFalse();
    expect($mailboxResponses->isEmpty())->toBeTrue();
})->with([
    'credentials' => ['unauthorized', 'Mailcow denied access. Check the configured key and allowed server IP.', 1],
    'rate limiting' => ['rate limit', 'Mailcow is rate limiting discovery. Try refreshing again shortly.', 1],
    'connection retry' => ['unreachable', 'Mailcow could not be reached. Try refreshing again.', 2],
    'server retry' => ['server error', 'Mailcow discovery failed. Try refreshing again.', 2],
    'redirect refused' => ['redirect', 'Mailcow discovery failed. Try refreshing again.', 1],
    'partial status' => ['partial status', 'Mailcow discovery failed. Try refreshing again.', 1],
    'count mismatch' => ['partial count', 'Mailcow returned an invalid or incomplete inventory. Try refreshing again.', 1],
    'next page' => ['next page', 'Mailcow returned an invalid or incomplete inventory. Try refreshing again.', 1],
    'missing parent' => ['unexpected domain', 'Mailcow returned an invalid or incomplete inventory. Try refreshing again.', 1],
    'conflicting duplicates' => ['conflicting duplicates', 'Mailcow returned an invalid or incomplete inventory. Try refreshing again.', 1],
    'error array' => ['error envelope', 'Mailcow returned an invalid or incomplete inventory. Try refreshing again.', 1],
    'error object' => ['error object', 'Mailcow returned an invalid or incomplete inventory. Try refreshing again.', 1],
    'malformed JSON' => ['malformed JSON', 'Mailcow returned an invalid or incomplete inventory. Try refreshing again.', 1],
    'malformed row' => ['malformed row', 'Mailcow returned an invalid or incomplete inventory. Try refreshing again.', 1],
]);

test('empty complete snapshots revoke missing approvals and returning inventory requires explicit reapproval', function () {
    $admin = User::factory()->create();
    $refreshAdmin = User::factory()->create();
    $inventory = app(MailcowInventory::class);
    $settings = app(AccessSettings::class);
    $domains = [['domain_name' => 'example.test', 'active' => '1']];
    $mailboxes = [['username' => 'person@example.test', 'domain' => 'example.test', 'active' => 1]];
    Http::fake([
        'https://mail.example.test/api/v1/get/domain/all' => Http::sequence()->push($domains)->push('{}')->push($domains),
        'https://mail.example.test/api/v1/get/mailbox/all' => Http::sequence()->push($mailboxes)->push([])->push($mailboxes),
    ]);

    $inventory->refresh($admin);
    $domain = Domain::query()->sole();
    $mailbox = Mailbox::query()->sole();
    $settings->setDomain($admin, $domain->id, true, $domain->access_revision);
    $mailbox->forceFill(['ai_enabled' => true])->save();
    $settings->updateNotificationEmail($admin, 'ops@example.test');
    $lastSeen = $mailbox->last_seen_at;

    $this->travel(1)->minutes();
    $empty = $inventory->refresh($refreshAdmin);

    expect($empty)->toMatchArray(['domain_count' => 0, 'mailbox_count' => 0])
        ->and($empty['inventory']['status'])->toBe('fresh')
        ->and($mailbox->refresh()->last_seen_at->eq($lastSeen))->toBeTrue()
        ->and($mailbox->present_on_server)->toBeFalse()
        ->and($mailbox->hasEffectiveAiAccess())->toBeFalse()
        ->and($domain->refresh()->present_on_server)->toBeFalse();
    expect(fn () => $settings->setDomain($admin, $domain->id, true, $domain->fresh()->access_revision))->toThrow(AccessSettingsException::class);
    expect(fn () => $settings->setMailbox($admin, $mailbox->id, true, $mailbox->fresh()->accessVersion(), true))->toThrow(AccessSettingsException::class);
    expect($settings->setMailbox($admin, $mailbox->id, false, $mailbox->fresh()->accessVersion())['mailbox']['ai_enabled'])->toBeFalse();

    $inventory->refresh($refreshAdmin);

    expect($domain->refresh()->ai_enabled)->toBeFalse()
        ->and($mailbox->refresh()->ai_enabled)->toBeFalse()
        ->and($mailbox->present_on_server)->toBeTrue()
        ->and($settings->globalSettings())->toBe(['notification_email' => 'ops@example.test']);
    $changes = AccessAuditLog::query()->where('action', 'source_missing')->orderBy('id')->get();
    expect($changes->pluck('actor_user_id')->all())->toBe([$refreshAdmin->id, $refreshAdmin->id])
        ->and($changes->pluck('target_type')->all())->toBe(['domain', 'mailbox'])
        ->and($changes[1]->old_value)->toBe(['value' => true])
        ->and($changes[1]->new_value)->toBe(['value' => false]);
});

test('a changed source creation timestamp revokes the old approval while a new mailbox starts disabled', function () {
    $admin = User::factory()->create();
    $inventory = app(MailcowInventory::class);
    $settings = app(AccessSettings::class);
    $current = ['username' => 'person@example.test', 'domain' => 'example.test', 'active' => 1, 'created' => '2025-02-01 12:01:00'];
    Http::fake([
        'https://mail.example.test/api/v1/get/domain/all' => Http::response([['domain_name' => 'example.test', 'active' => 1]]),
        'https://mail.example.test/api/v1/get/mailbox/all' => Http::sequence()->push([$current])->push([
            [...$current, 'created' => '2025-02-02 12:01:00'],
            ['username' => 'new@example.test', 'domain' => 'example.test', 'active' => 1],
        ]),
    ]);
    $inventory->refresh($admin);
    $domain = Domain::query()->sole();
    $mailbox = Mailbox::query()->sole();
    $settings->setDomain($admin, $domain->id, true, $domain->access_revision);
    $mailbox->forceFill(['ai_enabled' => true])->save();

    $inventory->refresh($admin);

    expect($domain->refresh()->allowsAiAccess())->toBeTrue()
        ->and($mailbox->refresh()->hasEffectiveAiAccess())->toBeFalse()
        ->and($settings->mailboxes(1, 25, $domain->id, null)['mailboxes'])->toHaveCount(2);
    expect(Mailbox::query()->where('email', 'new@example.test')->sole()->hasEffectiveAiAccess())->toBeFalse();
    $this->assertDatabaseHas('access_audit_logs', ['action' => 'source_replaced', 'actor_user_id' => $admin->id, 'target_id' => $mailbox->id]);
});

test('effective access uses both source states even when the local approvals are retained', function () {
    $domain = Domain::factory()->create(['name' => 'example.test', 'ai_enabled' => true]);
    $mailbox = Mailbox::factory()->for($domain)->create(['email' => 'person@example.test', 'ai_enabled' => true]);

    AppSetting::shared()->forceFill(['inventory_synced_at' => now()])->save();
    $mailbox->forceFill([
        'credential_state' => Mailbox::CredentialConnected,
        'credential_marker' => 'fixture-marker',
        'credential_remote_id' => 10,
        'credential_password' => 'fixture-password',
        'credential_protocols' => ['imap'],
        'credential_verified_at' => now(),
    ])->save();

    expect($mailbox->hasEffectiveAiAccess())->toBeTrue();
    $domain->update(['source_active' => false]);
    expect($mailbox->refresh()->hasEffectiveAiAccess())->toBeFalse();
    $domain->update(['source_active' => true]);
    $mailbox->update(['source_active' => false]);
    expect($mailbox->refresh()->hasEffectiveAiAccess())->toBeFalse();
});

test('an insecure discovery URL is rejected before the API key can be sent', function () {
    config(['services.mailcow.url' => 'http://mail.example.test/api/v1']);

    $summary = app(MailcowInventory::class)->refresh(User::factory()->create());

    expect($summary['inventory']['status'])->toBe('stale');
    Http::assertNothingSent();
});

test('the Mailcow sync command saves inventory and reports the counts', function () {
    $admin = User::factory()->create();
    Http::fake([
        'https://mail.example.test/api/v1/get/domain/all' => Http::response([['domain_name' => 'example.test', 'active' => 1]]),
        'https://mail.example.test/api/v1/get/mailbox/all' => Http::response([
            ['username' => 'person@example.test', 'domain' => 'example.test', 'active' => 1],
        ]),
    ]);

    $this->artisan('mailcow:sync', ['admin' => $admin->email])
        ->expectsOutput('Mailcow sync complete. Domains: 1. Mailboxes: 1.')
        ->expectsOutputToContain('Last successful sync:')
        ->assertSuccessful();

    $this->assertDatabaseHas('domains', ['name' => 'example.test']);
    $this->assertDatabaseHas('mailboxes', ['email' => 'person@example.test', 'ai_enabled' => false]);
});

test('the Mailcow sync command refuses a disabled admin before contacting Mailcow', function () {
    $admin = User::factory()->create(['is_active' => false]);

    $this->artisan('mailcow:sync', ['admin' => $admin->email])
        ->expectsOutput('Pass the email address of an active application administrator.')
        ->assertFailed();

    Http::assertNothingSent();
});

test('the Mailcow sync command reports a failed refresh without printing upstream details', function () {
    $admin = User::factory()->create();
    Http::fake([
        'https://mail.example.test/api/v1/get/domain/all' => Http::response('fixture-api-key', 401),
    ]);

    $this->artisan('mailcow:sync', ['admin' => $admin->email])
        ->expectsOutput('Mailcow denied access. Check the configured key and allowed server IP.')
        ->doesntExpectOutputToContain('fixture-api-key')
        ->assertFailed();
});

test('saved mailbox approvals and the notification setting survive a database reconnect', function () {
    $databasePath = tempnam(sys_get_temp_dir(), 'mailcow-settings-');
    $originalConnection = DB::getDefaultConnection();
    config(['database.connections.mailcow_restart' => [
        ...config('database.connections.sqlite'),
        'url' => null,
        'database' => $databasePath,
    ]]);
    DB::setDefaultConnection('mailcow_restart');

    try {
        $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
        Http::fake([
            'https://mail.example.test/api/v1/get/domain/all' => Http::response([['domain_name' => 'example.test', 'active' => 1]]),
            'https://mail.example.test/api/v1/get/mailbox/all' => Http::response([
                ['username' => 'person@example.test', 'domain' => 'example.test', 'active' => 1],
            ]),
        ]);
        $admin = User::factory()->create();
        app(MailcowInventory::class)->refresh($admin);
        $settings = app(AccessSettings::class);
        $domain = Domain::query()->sole();
        $settings->setDomain($admin, $domain->id, true, $domain->access_revision);
        Mailbox::query()->sole()->forceFill(['ai_enabled' => true])->save();
        $settings->updateNotificationEmail($admin, 'ops@example.test');

        DB::purge('mailcow_restart');
        $reconnectedSettings = app(AccessSettings::class);

        expect($reconnectedSettings->mailboxes(1, 25, null, null)['mailboxes'][0])->toMatchArray(['ai_enabled' => true, 'effective_access' => false, 'credential_status' => 'pending_authorization'])
            ->and($reconnectedSettings->globalSettings())->toBe(['notification_email' => 'ops@example.test']);
    } finally {
        DB::purge('mailcow_restart');
        DB::setDefaultConnection($originalConnection);
        unlink($databasePath);
    }
});
