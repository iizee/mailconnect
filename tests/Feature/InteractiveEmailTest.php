<?php

use App\Exceptions\AccessSettingsException;
use App\Exceptions\MailcowCredentialException;
use App\Models\AppSetting;
use App\Models\Domain;
use App\Models\Mailbox;
use App\Models\User;
use App\Services\InteractiveEmail;
use App\Services\MailboxSmtp;
use App\Services\MailcowService;
use App\Services\SmtpSubmissionTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Mockery\MockInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;
use Symfony\Component\Mime\Email;

uses(RefreshDatabase::class);

beforeEach(function () {
    AppSetting::shared()->forceFill(['inventory_synced_at' => now()])->save();
    config(['services.mailcow.sending_paused' => false]);
    Http::preventStrayRequests();
    Mail::fake();
    $this->admin = User::factory()->create();
    $this->mailbox = sendingMailbox('alpha.example.test', 21);
});

function sendingMailbox(string $domainName, int $remoteId): Mailbox
{
    $domain = Domain::factory()->create(['name' => $domainName, 'ai_enabled' => true]);

    return Mailbox::factory()->withVerifiedSmtp($remoteId)->for($domain)->create(['email' => 'sender@'.$domainName]);
}

function prepareFixtureEmail(User $admin, Mailbox $mailbox, string $body = "  Fixture text.\r\nSecond line.  "): array
{
    return app(InteractiveEmail::class)->prepare($admin, $mailbox->email, ['qa@recipient.example.test'], 'Fixture subject', $body);
}

function confirmFixtureEmail(User $admin, array $prepared): array
{
    return app(InteractiveEmail::class)->confirm($admin, $prepared['preview']['action_reference'], $prepared['confirmation']);
}

function fakeSendLookup(): void
{
    $mailcow = Mockery::mock(MailcowService::class);
    app()->instance(MailcowService::class, $mailcow);
    $mailcow->shouldReceive('verifySource')->andReturn('mail.example.test');
    $mailcow->shouldReceive('findAppPassword')->andReturnUsing(
        fn (string $mailbox, string $marker, int $id, ?string $secret, string $protocol): array => [
            'id' => $id,
            'protocol_only' => $protocol === 'smtp' && $secret === null && $marker === 'smtp-example-'.$id,
        ],
    );
}

function smtpFixtureStream(bool $startTls = true): AbstractStream&MockInterface
{
    $stream = Mockery::mock(AbstractStream::class);
    $stream->shouldReceive('setHost', 'setPort', 'disableTls')->andReturnSelf();
    $stream->shouldReceive('isTLS')->andReturn(false);
    $stream->shouldReceive('getDebug')->andReturn('');
    if ($startTls) {
        $stream->shouldReceive('hasPendingData')->once()->andReturn(false);
        $stream->shouldReceive('startTLS')->once()->andReturn(true);
    } else {
        $stream->shouldNotReceive('startTLS');
    }

    return $stream;
}

test('a reviewed message uses the canonical From, envelope and credential for each mailbox', function () {
    $other = sendingMailbox('beta.example.test', 22);
    fakeSendLookup();
    $this->mock(MailboxSmtp::class)->shouldReceive('submit')->twice()->andReturnUsing(
        function (string $host, Email $email, Envelope $envelope, string $password, Closure $check): string {
            $check();
            $id = $email->getFrom()[0]->getAddress() === $this->mailbox->email ? 21 : 22;
            $domain = $id === 21 ? 'alpha.example.test' : 'beta.example.test';
            expect($host)->toBe('mail.example.test')
                ->and($email->getFrom()[0]->getAddress())->toBe('sender@'.$domain)
                ->and($envelope->getSender()->getAddress())->toBe('sender@'.$domain)
                ->and($password)->toBe('fixture-smtp-'.$id)
                ->and($envelope->getRecipients()[0]->getAddress())->toBe('qa@recipient.example.test')
                ->and($email->getSubject())->toBe('Fixture subject')
                ->and($email->getTextBody())->toBe("  Fixture text.\nSecond line.  ")
                ->and($email->getHtmlBody())->toBeNull()
                ->and($email->getReplyTo())->toBe([])
                ->and($email->getBcc())->toBe([])
                ->and($email->getHeaders()->get('Message-ID')->getBodyAsString())->toEndWith('@'.$domain.'>');

            return 'sent';
        },
    );

    foreach ([$this->mailbox, $other] as $sender) {
        $prepared = prepareFixtureEmail($this->admin, $sender);
        $ref = $prepared['preview']['action_reference'];
        $row = DB::table('interactive_email_actions')->where('id', $ref)->first();
        expect($prepared['preview']['body'])->toBe("  Fixture text.\nSecond line.  ")
            ->and($prepared['preview']['from'])->toBe($sender->email)
            ->and($row->encrypted_draft)->not->toContain('Fixture text', 'qa@recipient')
            ->and($row->confirmation_hash)->not->toBe($prepared['confirmation']);

        $result = confirmFixtureEmail($this->admin, $prepared);
        expect($result)->toMatchArray(['correlation_id' => $ref, 'status' => 'sent'])
            ->and(confirmFixtureEmail($this->admin, $prepared))->toBe($result);
        $this->assertDatabaseHas('interactive_email_actions', ['id' => $ref, 'status' => 'sent', 'encrypted_draft' => null]);
    }
    Mail::assertNothingOutgoing();
});

test('only SMTP-approved senders are listed and authorization is rechecked after preview', function () {
    $other = sendingMailbox('beta.example.test', 22);
    $other->forceFill(['smtp_credential_state' => Mailbox::CredentialNone])->save();
    $this->mock(MailboxSmtp::class)->shouldNotReceive('submit');
    expect(app(InteractiveEmail::class)->sendableMailboxes(1, 25)['mailboxes'])->toBe([['email' => $this->mailbox->email]]);
    expect(fn () => prepareFixtureEmail($this->admin, $other))->toThrow(AccessSettingsException::class);
    expect(fn () => app(InteractiveEmail::class)->prepare($this->admin, 'spoof@example.test', ['qa@recipient.example.test'], 'Example', 'Body'))
        ->toThrow(AccessSettingsException::class);

    $prepared = prepareFixtureEmail($this->admin, $this->mailbox);
    $this->mailbox->domain->forceFill(['ai_enabled' => false])->save();
    expect(fn () => confirmFixtureEmail($this->admin, $prepared))->toThrow(AccessSettingsException::class);
    Http::assertNothingSent();
});

test('draft revisions, expiry, and administrator identity restrict confirmation', function () {
    $this->mock(MailboxSmtp::class)->shouldNotReceive('submit');
    $first = prepareFixtureEmail($this->admin, $this->mailbox);
    $edited = prepareFixtureEmail($this->admin, $this->mailbox, 'Replacement body.');
    $otherAdmin = User::factory()->create();

    expect(fn () => confirmFixtureEmail($this->admin, $first))->toThrow(AccessSettingsException::class)
        ->and(fn () => confirmFixtureEmail($otherAdmin, $edited))->toThrow(AccessSettingsException::class)
        ->and(fn () => confirmFixtureEmail($this->admin, [...$edited, 'confirmation' => str_repeat('0', 64)]))->toThrow(AccessSettingsException::class);
    $this->assertDatabaseHas('interactive_email_actions', ['id' => $first['preview']['action_reference'], 'status' => 'superseded', 'encrypted_draft' => null]);
    $this->travel(10)->minutes();
    expect(fn () => confirmFixtureEmail($this->admin, $edited))->toThrow(AccessSettingsException::class);
    $this->assertDatabaseHas('interactive_email_actions', ['id' => $edited['preview']['action_reference'], 'status' => 'expired', 'encrypted_draft' => null]);
});

test('unsafe message fields are rejected before any draft is stored', function (array $recipients, string $subject, string $body) {
    $this->mock(MailboxSmtp::class)->shouldNotReceive('submit');
    expect(fn () => app(InteractiveEmail::class)->prepare($this->admin, $this->mailbox->email, $recipients, $subject, $body))
        ->toThrow(AccessSettingsException::class);
    $this->assertDatabaseEmpty('interactive_email_actions');
})->with([
    'invalid recipient' => [['invalid'], 'Hi', 'Body'],
    'header injection' => [['qa@recipient.example.test'], "Hello\r\nBcc: qa@recipient.example.test", 'Body'],
    'recipient injection' => [["qa@recipient.example.test\r\nCc: other@recipient.example.test"], 'Hi', 'Body'],
    'duplicate addresses' => [['qa@recipient.example.test', 'QA@recipient.example.test'], 'Hi', 'Body'],
    'recipient cap' => [array_fill(0, 6, 'qa@recipient.example.test'), 'Hi', 'Body'],
    'invalid body' => [['qa@recipient.example.test'], 'Hi', "Text\0Bytes"],
]);

test('the backend owns both hourly caps and the independent pause', function () {
    config(['services.mailcow.mailbox_hourly_send_limit' => 1, 'services.mailcow.global_hourly_send_limit' => 2]);
    $other = sendingMailbox('beta.example.test', 22);
    $third = sendingMailbox('gamma.example.test', 23);
    fakeSendLookup();
    $this->mock(MailboxSmtp::class)->shouldReceive('submit')->twice()->andReturn('sent');

    expect(confirmFixtureEmail($this->admin, prepareFixtureEmail($this->admin, $this->mailbox))['status'])->toBe('sent');
    $capped = prepareFixtureEmail($this->admin, $this->mailbox);
    expect(fn () => confirmFixtureEmail($this->admin, $capped))->toThrow(AccessSettingsException::class, 'hourly send limit');
    expect(confirmFixtureEmail($this->admin, prepareFixtureEmail($this->admin, $other))['status'])->toBe('sent');
    $prepared = prepareFixtureEmail($this->admin, $third);
    expect(fn () => confirmFixtureEmail($this->admin, $prepared))->toThrow(AccessSettingsException::class, 'hourly send limit');

    config(['services.mailcow.sending_paused' => true]);
    expect(fn () => confirmFixtureEmail($this->admin, $prepared))->toThrow(AccessSettingsException::class, 'paused')
        ->and(app(InteractiveEmail::class)->sendableMailboxes(1, 25))->toMatchArray(['paused' => true, 'mailboxes' => []]);
});

test('an overlapping confirmation only reports the in-flight attempt', function () {
    fakeSendLookup();
    $prepared = prepareFixtureEmail($this->admin, $this->mailbox);
    $this->mock(MailboxSmtp::class)->shouldReceive('submit')->once()->andReturnUsing(function () use ($prepared): string {
        expect(confirmFixtureEmail($this->admin, $prepared)['status'])->toBe('sending');

        return 'sent';
    });

    expect(confirmFixtureEmail($this->admin, $prepared)['status'])->toBe('sent');
});

test('the SMTP adapter distinguishes rejection from loss of the final reply and never exposes transport details', function (string $outcome) {
    fakeSendLookup();
    Log::spy();
    $stream = smtpFixtureStream();
    $turn = ['220 test', '250-test', '250 STARTTLS', '220 upgrade', '250-test', '250 AUTH PLAIN', '235 verified', '250 sender', '250 recipient', '354 body'];
    $turn[] = match ($outcome) {
        'sent' => '250 accepted',
        'failed' => '550 private-fixture-body',
        default => new TransportException('private-fixture-body fixture-smtp-21'),
    };
    if ($outcome === 'failed') {
        $turn[] = '250 reset';
    }
    $turn[] = '221 bye';
    $stream->shouldReceive('initialize')->once();
    $stream->shouldReceive('terminate')->once();
    $stream->shouldReceive('write');
    $stream->shouldReceive('flush')->once();
    $stream->shouldReceive('readLine')->andReturnUsing(function () use (&$turn): string {
        $reply = array_shift($turn);
        if ($reply instanceof Throwable) {
            throw $reply;
        }

        return $reply."\r\n";
    });
    $this->partialMock(MailboxSmtp::class)->shouldAllowMockingProtectedMethods()
        ->shouldReceive('transport')->once()->andReturn(
            (new SmtpSubmissionTransport('mail.example.test', 587, tls: false, stream: $stream))
                ->setRequireTls(true)->setUsername($this->mailbox->email)->setPassword('fixture-smtp-21')->setPingThreshold(PHP_INT_MAX),
        );
    $prepared = prepareFixtureEmail($this->admin, $this->mailbox, 'private-fixture-body');

    $result = confirmFixtureEmail($this->admin, $prepared);
    expect($result['status'])->toBe($outcome)
        ->and(json_encode($result))->not->toContain('private-fixture-body', 'fixture-smtp-21')
        ->and(confirmFixtureEmail($this->admin, $prepared))->toBe($result);
    $this->assertDatabaseHas('interactive_email_actions', [
        'id' => $prepared['preview']['action_reference'], 'status' => $outcome, 'encrypted_draft' => null,
    ]);
    Log::shouldNotHaveReceived('error');
    Mail::assertNothingOutgoing();
})->with(['sent', 'failed', 'unknown']);

test('SMTP credential verification requires authentication and sends no SMTP envelope or message', function () {
    $commands = [];
    $reply = ["220 ready\r\n", "250-example\r\n", "250 STARTTLS\r\n", "220 upgrade\r\n", "250-example\r\n", "250 AUTH PLAIN\r\n", "235 authenticated\r\n", "221 bye\r\n"];
    $stream = smtpFixtureStream();
    $stream->shouldReceive('initialize')->once();
    $stream->shouldReceive('terminate')->once();
    $stream->shouldReceive('readLine')->andReturn(...$reply);
    $stream->shouldReceive('write')->andReturnUsing(function (string $command) use (&$commands): void {
        $commands[] = explode(' ', trim($command), 2)[0];
    });
    $smtp = $this->partialMock(MailboxSmtp::class)->shouldAllowMockingProtectedMethods();
    $smtp->shouldReceive('transport')->once()->andReturn(
        (new SmtpSubmissionTransport('mail.example.test', 587, tls: false, stream: $stream))
            ->setRequireTls(true)->setUsername('sender@example.test')->setPassword('fixture-password'),
    );

    $smtp->verify('mail.example.test', 'sender@example.test', 'fixture-password');

    expect($commands)->toBe(['EHLO', 'STARTTLS', 'EHLO', 'AUTH', 'QUIT']);
});

test('SMTP verification refuses an unencrypted or unauthenticated session', function (bool $startTls) {
    $stream = smtpFixtureStream($startTls);
    $stream->shouldReceive('initialize')->once();
    $stream->shouldReceive('terminate')->once();
    $reply = $startTls
        ? ["220 ready\r\n", "250-example\r\n", "250 STARTTLS\r\n", "220 upgrade\r\n", "250 example\r\n", "221 bye\r\n"]
        : ["220 ready\r\n", "250-example\r\n", "250 AUTH PLAIN\r\n"];
    $stream->shouldReceive('readLine')->andReturn(...$reply);
    $stream->shouldReceive('write')->times($startTls ? 4 : 1)
        ->withArgs(fn (string $command): bool => ! str_starts_with($command, 'AUTH '));
    $smtp = $this->partialMock(MailboxSmtp::class)->shouldAllowMockingProtectedMethods();
    $smtp->shouldReceive('transport')->once()->andReturn(
        (new SmtpSubmissionTransport('mail.example.test', 587, tls: false, stream: $stream))
            ->setRequireTls(true)->setUsername('sender@example.test')->setPassword('fixture-password'),
    );

    expect(fn () => $smtp->verify('mail.example.test', 'sender@example.test', 'fixture-password'))
        ->toThrow(MailcowCredentialException::class, 'SMTP TLS verification or mailbox authentication failed.');
})->with(['missing STARTTLS' => [false], 'missing SMTP authentication' => [true]]);

test('Mailcow submission config starts on port 587 and requires a verified TLS upgrade', function () {
    $mailer = new class extends MailboxSmtp
    {
        public function transport(string $host, string $mailbox, string $password): SmtpSubmissionTransport
        {
            return parent::transport($host, $mailbox, $password);
        }
    };
    $transport = $mailer->transport('mail.example.test', 'sender@example.test', 'fixture-password');
    $stream = $transport->getStream();

    expect($stream->getPort())->toBe(587)
        ->and($stream->isTLS())->toBeFalse()
        ->and($transport->isAutoTls())->toBeTrue()
        ->and($transport->isTlsRequired())->toBeTrue()
        ->and($stream->getStreamOptions()['ssl'])->toMatchArray([
            'peer_name' => 'mail.example.test', 'verify_peer' => true, 'verify_peer_name' => true,
        ]);
});
