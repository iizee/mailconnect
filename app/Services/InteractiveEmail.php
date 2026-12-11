<?php

namespace App\Services;

use App\Exceptions\AccessSettingsException;
use App\Exceptions\MailcowCredentialException;
use App\Models\AppSetting;
use App\Models\Mailbox;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

class InteractiveEmail
{
    public const int MAX_RECIPIENTS = 5;

    public const int MAX_SUBJECT = 180;

    public const int MAX_BODY = 20_000;

    private const int DRAFT_MINUTES = 10;

    private const int ACTIVITY_RETENTION_DAYS = 30;

    private const string TABLE = 'interactive_email_actions';

    public function __construct(private MailcowService $mailcow, private MailboxSmtp $smtp) {}

    /** @return array{mailboxes: list<array{email: string}>, next_page: ?int, paused: bool} */
    public function sendableMailboxes(int $page, int $limit): array
    {
        if ($this->paused()) {
            return ['mailboxes' => [], 'next_page' => null, 'paused' => true];
        }

        $settings = AppSetting::shared();
        $mailboxes = Mailbox::query()->with('domain')->where('ai_enabled', true)
            ->where('source_active', true)->where('present_on_server', true)
            ->where('credential_state', Mailbox::CredentialConnected)
            ->where('smtp_credential_state', Mailbox::CredentialConnected)
            ->whereHas('domain', fn ($domain) => $domain
                ->where('ai_enabled', true)->where('source_active', true)->where('present_on_server', true))
            ->orderBy('email')->simplePaginate($limit, ['*'], 'page', $page);

        return [
            'mailboxes' => $mailboxes->getCollection()->filter(fn (Mailbox $mailbox): bool => $mailbox->hasApprovedSmtpAccess($settings))
                ->map(fn (Mailbox $mailbox): array => ['email' => $mailbox->email])->values()->all(),
            'next_page' => $mailboxes->hasMorePages() ? $page + 1 : null,
            'paused' => false,
        ];
    }

    /**
     * @param  list<string>  $recipients
     * @return array{preview: array{action_reference: string, expires_at: string, from: string, to: list<string>, subject: string, body: string}, confirmation: string}
     */
    public function prepare(
        User $actor,
        string $sender,
        #[SensitiveParameter] array $recipients,
        #[SensitiveParameter] string $subject,
        #[SensitiveParameter] string $body,
    ): array {
        $this->purgeExpiredDrafts();
        $draft = $this->draft($sender, $recipients, $subject, $body);

        return DB::transaction(function () use ($actor, $draft): array {
            $settings = AppSetting::shared(lockForUpdate: true);
            $mailbox = Mailbox::query()->with('domain')->where('email', strtolower($draft['from']))->first();
            $this->authorize($actor, $mailbox, $settings);

            $reference = (string) Str::uuid();
            $confirmation = bin2hex(random_bytes(32));
            $expiresAt = now()->addMinutes(self::DRAFT_MINUTES);
            $draft['from'] = $mailbox->email;

            DB::table(self::TABLE)->where('actor_user_id', $actor->id)->where('status', 'draft')->update([
                'status' => 'superseded',
                'encrypted_draft' => null,
                'confirmation_hash' => null,
                'completed_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table(self::TABLE)->insert([
                'id' => $reference,
                'actor_user_id' => $actor->id,
                'mailbox_id' => $mailbox->id,
                'mailbox_revision' => $mailbox->accessVersion(),
                'message_id' => $reference.'@'.$mailbox->domain->name,
                'confirmation_hash' => hash('sha256', $confirmation),
                'encrypted_draft' => Crypt::encryptString(json_encode($draft, JSON_THROW_ON_ERROR)),
                'status' => 'draft',
                'expires_at' => $expiresAt,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return [
                'preview' => [
                    'action_reference' => $reference,
                    'expires_at' => $expiresAt->toISOString(),
                    ...$draft,
                ],
                'confirmation' => $confirmation,
            ];
        });
    }

    /** @return array{correlation_id: string, status: string, message: string} */
    public function confirm(User $actor, string $reference, #[SensitiveParameter] string $confirmation): array
    {
        $this->purgeExpiredDrafts();
        $confirmationHash = hash('sha256', $confirmation);

        try {
            $attempt = DB::transaction(function () use ($actor, $reference, $confirmationHash): array {
                $settings = AppSetting::shared(lockForUpdate: true);
                $action = DB::table(self::TABLE)->where('id', $reference)->where('actor_user_id', $actor->id)
                    ->lockForUpdate()->first();

                if ($action === null || $action->confirmation_hash === null
                    || ! hash_equals($action->confirmation_hash, $confirmationHash)) {
                    throw new AccessSettingsException('This preview is unavailable. Prepare and review a new email.');
                }
                if ($action->status !== 'draft') {
                    return ['status' => $action->status];
                }
                if (now()->greaterThanOrEqualTo(Carbon::parse($action->expires_at))) {
                    throw new AccessSettingsException('This preview expired. Prepare and review a new email.');
                }

                $mailbox = Mailbox::query()->with('domain')->find($action->mailbox_id);
                $this->authorize($actor, $mailbox, $settings, $action->mailbox_revision);
                $this->checkCaps($mailbox->id);

                $draft = json_decode(Crypt::decryptString($action->encrypted_draft), true, flags: JSON_THROW_ON_ERROR);
                DB::table(self::TABLE)->where('id', $reference)->update([
                    'status' => 'sending',
                    'encrypted_draft' => null,
                    'claimed_at' => now(),
                    'updated_at' => now(),
                ]);

                return ['status' => 'claimed', 'mailbox' => $mailbox, 'draft' => $draft, 'message_id' => $action->message_id];
            });
        } catch (AccessSettingsException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new AccessSettingsException('The email could not be claimed. Check the preview status before preparing another email.');
        }

        if ($attempt['status'] !== 'claimed') {
            return $this->result($reference, $attempt['status']);
        }

        $status = $this->dispatch($actor, $attempt['mailbox'], $attempt['draft'], $attempt['message_id']);

        try {
            DB::table(self::TABLE)->where('id', $reference)->where('status', 'sending')->update([
                'status' => $status,
                'completed_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (Throwable) {
            return $this->result($reference, 'unknown');
        }

        return $this->result($reference, $status);
    }

    /** @param array{from: string, to: list<string>, subject: string, body: string} $draft */
    private function dispatch(User $actor, Mailbox $mailbox, #[SensitiveParameter] array $draft, string $messageId): string
    {
        try {
            $host = $this->mailcow->verifySource($mailbox->email, $mailbox->domain->name, $mailbox->source_created);
            $owned = $this->mailcow->findAppPassword(
                $mailbox->email, $mailbox->smtp_credential_marker, $mailbox->smtp_credential_remote_id, null, 'smtp',
            );
            if ($owned === null || ! $owned['protocol_only']) {
                return 'failed';
            }

            $sender = new Address($mailbox->email);
            $recipients = array_map(static fn (string $address): Address => new Address($address), $draft['to']);
            $email = (new Email)->from($sender)->to(...$recipients)->subject($draft['subject'])->text($draft['body']);
            $email->getHeaders()->addIdHeader('Message-ID', $messageId);
            $check = function () use ($actor, $mailbox): void {
                $this->authorize($actor, $mailbox->fresh('domain'), AppSetting::shared(), $mailbox->accessVersion());
            };
            $check();
        } catch (Throwable) {
            return 'failed';
        }

        try {
            return $this->smtp->submit($host, $email, new Envelope($sender, $recipients), $mailbox->smtp_credential_password, $check);
        } catch (MailcowCredentialException) {
            return 'failed';
        } catch (Throwable) {
            return 'unknown';
        }
    }

    private function authorize(User $actor, ?Mailbox $mailbox, AppSetting $settings, ?string $revision = null): void
    {
        if ($this->paused()) {
            throw new AccessSettingsException('Interactive sending is paused.');
        }
        if (! User::query()->whereKey($actor->id)->where('is_active', true)->exists()
            || ! $mailbox?->hasApprovedSmtpAccess($settings)
            || ($revision !== null && $mailbox->accessVersion() !== $revision)) {
            throw new AccessSettingsException('The sender is no longer authorized for SMTP. Review mailbox access and prepare a new email.');
        }
    }

    private function paused(): bool
    {
        return filter_var(config('services.mailcow.sending_paused'), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) !== false;
    }

    private function checkCaps(int $mailboxId): void
    {
        $mailboxLimit = filter_var(config('services.mailcow.mailbox_hourly_send_limit'), FILTER_VALIDATE_INT);
        $globalLimit = filter_var(config('services.mailcow.global_hourly_send_limit'), FILTER_VALIDATE_INT);
        if ($mailboxLimit < 1 || $globalLimit < 1) {
            throw new AccessSettingsException('Interactive sending limits are unavailable.');
        }

        $recent = DB::table(self::TABLE)->where('claimed_at', '>=', now()->subHour());
        if ($recent->count() >= $globalLimit || $recent->where('mailbox_id', $mailboxId)->count() >= $mailboxLimit) {
            throw new AccessSettingsException('The hourly send limit has been reached. Try again later with a new preview.');
        }
    }

    /**
     * @param  list<string>  $recipients
     * @return array{from: string, to: list<string>, subject: string, body: string}
     */
    private function draft(
        string $sender,
        #[SensitiveParameter] array $recipients,
        #[SensitiveParameter] string $subject,
        #[SensitiveParameter] string $body,
    ): array {
        if (! array_is_list($recipients) || count($recipients) < 1 || count($recipients) > self::MAX_RECIPIENTS
            || ! $this->addressIsValid($sender)) {
            throw new AccessSettingsException('Provide the approved sender address and one to '.self::MAX_RECIPIENTS.' recipient addresses.');
        }

        foreach ($recipients as $address) {
            if (! is_string($address) || ! $this->addressIsValid($address)) {
                throw new AccessSettingsException('Each recipient must be a valid email address without a display name.');
            }
        }
        if (count(array_unique(array_map(strtolower(...), $recipients))) !== count($recipients)) {
            throw new AccessSettingsException('Provide each recipient only once.');
        }
        if (trim($subject) === '' || mb_strlen($subject) > self::MAX_SUBJECT || preg_match('/\p{C}/u', $subject) !== 0) {
            throw new AccessSettingsException('Provide a single-line subject without control characters.');
        }

        $body = str_replace(["\r\n", "\r"], "\n", $body);
        if (trim($body) === '' || strlen($body) > self::MAX_BODY || ! mb_check_encoding($body, 'UTF-8')
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $body)) {
            throw new AccessSettingsException('Provide a plain-text body of up to '.self::MAX_BODY.' bytes without control characters.');
        }

        return ['from' => $sender, 'to' => $recipients, 'subject' => $subject, 'body' => $body];
    }

    private function addressIsValid(string $address): bool
    {
        return strlen($address) <= 254 && preg_match('/[\x00-\x20\x7F]/', $address) === 0
            && filter_var($address, FILTER_VALIDATE_EMAIL) !== false;
    }

    public function purgeExpiredDrafts(): int
    {
        $expired = DB::table(self::TABLE)->where('status', 'draft')->where('expires_at', '<=', now())->update([
            'status' => 'expired',
            'encrypted_draft' => null,
            'confirmation_hash' => null,
            'completed_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table(self::TABLE)->where('status', 'sending')->where('claimed_at', '<=', now()->subMinutes(2))->update([
            'status' => 'unknown',
            'completed_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table(self::TABLE)->where('completed_at', '<', now()->subDays(self::ACTIVITY_RETENTION_DAYS))->delete();

        return $expired;
    }

    /** @return array{correlation_id: string, status: string, message: string} */
    private function result(string $reference, string $status): array
    {
        return [
            'correlation_id' => $reference,
            'status' => $status,
            'message' => match ($status) {
                'sent' => 'Mailcow accepted the email for delivery.',
                'failed' => 'Mailcow did not accept this submission, or authorization changed before sending.',
                'sending' => 'This email is already being submitted. Check its status again.',
                default => 'Mailcow acceptance is unknown. Verify delivery before preparing another email.',
            },
        ];
    }
}
