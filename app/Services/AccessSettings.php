<?php

namespace App\Services;

use App\Exceptions\AccessSettingsException;
use App\Models\AccessAuditLog;
use App\Models\AppSetting;
use App\Models\Domain;
use App\Models\Mailbox;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AccessSettings
{
    public const int DEFAULT_LIMIT = 25;

    public const int MAX_LIMIT = 100;

    public const int MAX_PAGE = 100_000;

    public const int DOMAIN_BATCH_LIMIT = 2;

    private const int REVOCATION_BATCH_LIMIT = 30;

    private const int REVOCATION_BATCH_SECONDS = 12;

    public const string DOMAIN_ACCESS_NOTICE = 'Disabling a domain blocks access immediately and retains individual approvals. Choose previously approved mailboxes to reconnect when enabling a domain. New mailboxes require individual approval.';

    public function __construct(private MailboxCredentials $credentials, private SmtpMailboxCredentials $smtpCredentials) {}

    /** @return array<string, mixed> */
    public function domains(int $page, int $limit): array
    {
        return DB::transaction(function () use ($page, $limit): array {
            $inventory = AppSetting::shared()->inventoryStatus();
            $domains = Domain::query()->withCount(['mailboxes as pending_revocations' => fn ($query) => $query
                ->where(fn ($query) => $query->where('credential_state', Mailbox::CredentialRevoking)
                    ->orWhere('smtp_credential_state', Mailbox::CredentialRevoking))])
                ->orderBy('name')->simplePaginate($limit, ['*'], 'page', $page);

            return [
                'domains' => $domains->getCollection()->map($this->domainData(...))->all(),
                'next_page' => $domains->hasMorePages() ? $page + 1 : null,
                'inventory' => $inventory,
                'domain_access_notice' => self::DOMAIN_ACCESS_NOTICE,
            ];
        });
    }

    /** @return array<string, mixed> */
    public function mailboxes(int $page, int $limit, ?int $domainId, ?string $search): array
    {
        return DB::transaction(function () use ($page, $limit, $domainId, $search): array {
            $settings = AppSetting::shared();
            $query = Mailbox::query()->with('domain')->orderBy('email');
            if ($domainId !== null) {
                if (! Domain::query()->whereKey($domainId)->exists()) {
                    throw new AccessSettingsException('Domain not found.');
                }

                $query->where('domain_id', $domainId);
            }
            if ($search !== null && trim($search) !== '') {
                $literal = strtr(strtolower(trim($search)), ['!' => '!!', '%' => '!%', '_' => '!_']);
                $query->whereRaw("email like ? escape '!'", ['%'.$literal.'%']);
            }

            $mailboxes = $query->simplePaginate($limit, ['*'], 'page', $page);

            return [
                'mailboxes' => $mailboxes->getCollection()->map(fn (Mailbox $mailbox): array => $this->mailboxData($mailbox, $settings))->all(),
                'next_page' => $mailboxes->hasMorePages() ? $page + 1 : null,
                'inventory' => $settings->inventoryStatus(),
            ];
        });
    }

    /**
     * @param  list<array{id: int, revision: string}>  $reconnect
     * @return array<string, mixed>
     */
    public function setDomain(User $actor, int $id, bool $enabled, int $revision, array $reconnect = [], bool $aclConfirmed = false): array
    {
        if (count($reconnect) > self::DOMAIN_BATCH_LIMIT || ($reconnect !== [] && (! $enabled || ! $aclConfirmed))) {
            throw new AccessSettingsException('Confirm the Mailcow app-password permission for each selected mailbox.');
        }

        $targets = DB::transaction(function () use ($actor, $id, $enabled, $revision, $reconnect): array {
            $settings = AppSetting::shared(lockForUpdate: true);
            $domain = Domain::query()->find($id) ?? throw new AccessSettingsException('Domain not found.');

            $this->checkRevision($domain->access_revision, $revision);
            if ($enabled && ! $domain->isAvailable()) {
                throw new AccessSettingsException('This domain is inactive or missing in Mailcow.');
            }

            $selected = $domain->mailboxes()->whereKey(array_column($reconnect, 'id'))->get()->keyBy('id');
            foreach ($reconnect as $selection) {
                $mailbox = $selected->get($selection['id']);
                $mailbox?->setRelation('domain', $domain);
                if ($mailbox === null || ! $mailbox->ai_enabled || ! $mailbox->isAvailable()
                    || $mailbox->credential_state === Mailbox::CredentialRevoking
                    || $mailbox->accessVersion() !== $selection['revision']) {
                    throw new AccessSettingsException('The selected mailbox approvals changed. Reload settings and review the selection again.');
                }
            }

            $this->changeApproval($settings, $actor, $domain, $enabled);

            if ($enabled) {
                return $selected->mapWithKeys(fn (Mailbox $mailbox): array => [$mailbox->id => $mailbox->accessVersion()])->all();
            }

            foreach (['imap', 'smtp'] as $protocol) {
                $state = Mailbox::credentialField($protocol, 'state');
                $domain->mailboxes()->whereNotNull(Mailbox::credentialField($protocol, 'marker'))
                    ->where($state, '!=', Mailbox::CredentialRevoking)
                    ->update([
                        $state => Mailbox::CredentialRevoking,
                        Mailbox::credentialField($protocol, 'verified_at') => null,
                        Mailbox::credentialField($protocol, 'error') => null,
                        'access_revision' => DB::raw('access_revision + 1'),
                    ]);
            }

            return $domain->mailboxes()->where(fn ($query) => $query->where('credential_state', Mailbox::CredentialRevoking)
                ->orWhere('smtp_credential_state', Mailbox::CredentialRevoking))
                ->orderByRaw('(credential_error is not null or smtp_credential_error is not null)')->orderBy('id')
                ->limit(self::REVOCATION_BATCH_LIMIT)->pluck('access_revision', 'id')->all();
        });

        $processed = [];
        $deadline = hrtime(true) + self::REVOCATION_BATCH_SECONDS * 1_000_000_000;
        foreach ($targets as $mailboxId => $mailboxRevision) {
            if (! $enabled && hrtime(true) >= $deadline) {
                break;
            }
            $processed[] = $mailboxId;
            try {
                if ($enabled) {
                    $this->credentials->connect($actor, $mailboxId, $mailboxRevision);
                } else {
                    $this->revokeMailboxCredentials($actor, $mailboxId);
                }
            } catch (AccessSettingsException) {
                // The result below shows the latest state, including any pending revocation.
            }
        }

        $settings = AppSetting::shared();
        $domain = Domain::query()->findOrFail($id);
        $results = $domain->mailboxes()->whereKey($processed)->orderBy('email')->get()
            ->map(fn (Mailbox $mailbox): array => $this->mailboxData($mailbox->setRelation('domain', $domain), $settings));

        return [
            'domain' => $this->domainData($domain),
            'domain_access_notice' => self::DOMAIN_ACCESS_NOTICE,
            'mailboxes' => $results->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function setMailbox(
        User $actor,
        int $id,
        bool $enabled,
        string $revision,
        bool $aclConfirmed = false,
        bool $retryRevocation = false,
    ): array {
        if ($enabled && (! $aclConfirmed || $retryRevocation)) {
            throw new AccessSettingsException('Confirm that App Passwords is allowed for this mailbox in Mailcow.');
        }
        $nextRevision = DB::transaction(function () use ($actor, $id, $enabled, $revision, $retryRevocation): string {
            $settings = AppSetting::shared(lockForUpdate: true);
            $mailbox = Mailbox::query()->with('domain')->find($id) ?? throw new AccessSettingsException('Mailbox not found.');

            $this->checkRevision($mailbox->accessVersion(), $revision);
            if ($retryRevocation) {
                if ($mailbox->credential_state !== Mailbox::CredentialRevoking) {
                    throw new AccessSettingsException('This mailbox has no pending revocation. Reload its current status.');
                }

                return $revision;
            }
            if ($enabled && ! $mailbox->isAvailable()) {
                throw new AccessSettingsException('This mailbox is inactive or missing in Mailcow.');
            }
            if ($enabled && ! $mailbox->domain?->allowsAiAccess()) {
                throw new AccessSettingsException('Enable AI access for the available parent domain before approving this mailbox.');
            }
            if ($enabled && $mailbox->credential_state === Mailbox::CredentialRevoking) {
                throw new AccessSettingsException('Complete the pending credential revocation before enabling this mailbox.');
            }

            $this->changeApproval($settings, $actor, $mailbox, $enabled);
            if (! $enabled) {
                $mailbox->requireCredentialRevocation();
                if ($mailbox->credential_marker === null && $mailbox->credential_state === Mailbox::CredentialBlocked) {
                    $mailbox->credential_state = Mailbox::CredentialNone;
                    $mailbox->credential_error = null;
                    $mailbox->access_revision++;
                    $mailbox->save();
                }
            }

            return $mailbox->accessVersion();
        });

        if ($enabled) {
            $this->credentials->connect($actor, $id, $nextRevision);
        } else {
            $this->revokeMailboxCredentials($actor, $id);
        }

        return ['mailbox' => $this->mailboxData(Mailbox::query()->with('domain')->findOrFail($id), AppSetting::shared())];
    }

    /** @return array{mailbox: array<string, mixed>} */
    public function setMailboxSmtp(User $actor, int $id, bool $enabled, string $revision, bool $aclConfirmed): array
    {
        $nextRevision = DB::transaction(function () use ($actor, $id, $enabled, $revision, $aclConfirmed): string {
            $settings = AppSetting::shared(lockForUpdate: true);
            $mailbox = Mailbox::query()->with('domain')->find($id) ?? throw new AccessSettingsException('Mailbox not found.');
            $this->checkRevision($mailbox->accessVersion(), $revision);

            if ($enabled && (! $aclConfirmed || ! $mailbox->hasEffectiveAiAccess($settings))) {
                throw new AccessSettingsException('Connect the mailbox for IMAP and confirm its Mailcow App Passwords permission before authorizing SMTP.');
            }
            if ($enabled && $mailbox->smtp_credential_state === Mailbox::CredentialRevoking) {
                throw new AccessSettingsException('Complete the pending SMTP credential revocation before authorizing SMTP.');
            }
            if (! $enabled) {
                $mailbox->requireCredentialRevocation('smtp');
                if ($mailbox->smtp_credential_marker === null && $mailbox->smtp_credential_state === Mailbox::CredentialBlocked) {
                    $mailbox->smtp_credential_state = Mailbox::CredentialNone;
                    $mailbox->smtp_credential_error = null;
                    $mailbox->access_revision++;
                    $mailbox->save();
                }
            }

            AccessAuditLog::record($actor, 'set_mailbox_smtp_access', 'mailbox', $id, null, $enabled);

            return $mailbox->accessVersion();
        });

        if ($enabled) {
            $this->smtpCredentials->connect($actor, $id, $nextRevision);
        } else {
            $this->smtpCredentials->revoke($actor, $id);
        }

        return ['mailbox' => $this->mailboxData(Mailbox::query()->with('domain')->findOrFail($id), AppSetting::shared())];
    }

    private function revokeMailboxCredentials(User $actor, int $id): void
    {
        $this->smtpCredentials->revoke($actor, $id);
        $this->credentials->revoke($actor, $id);
    }

    /** @return array{notification_email: ?string} */
    public function globalSettings(): array
    {
        return ['notification_email' => AppSetting::shared()->notification_email];
    }

    /** @return array{notification_email: ?string} */
    public function updateNotificationEmail(User $actor, ?string $email): array
    {
        return DB::transaction(function () use ($actor, $email): array {
            $settings = AppSetting::shared(lockForUpdate: true);
            $previous = $settings->notification_email;
            if ($previous !== $email) {
                $settings->notification_email = $email;
                $settings->save();
                AccessAuditLog::record($actor, 'update_global_settings', 'app_setting', $settings->id, $previous, $email);
            }

            return ['notification_email' => $settings->notification_email];
        });
    }

    private function changeApproval(AppSetting $settings, User $actor, Domain|Mailbox $record, bool $enabled): void
    {
        if ($enabled && ! $settings->hasUsableInventory()) {
            throw new AccessSettingsException('Refresh Mailcow successfully before enabling access.');
        }

        $previous = $record->ai_enabled;
        if ($previous !== $enabled) {
            $record->ai_enabled = $enabled;
            $record->access_revision++;
            $record->save();
            $type = $record instanceof Domain ? 'domain' : 'mailbox';
            AccessAuditLog::record($actor, 'set_'.$type.'_access', $type, $record->id, $previous, $enabled);
        }
    }

    private function checkRevision(int|string $saved, int|string $requested): void
    {
        if ($saved !== $requested) {
            throw new AccessSettingsException('Access settings changed. Reload settings before retrying.');
        }
    }

    /** @return array{id: int, name: string, ai_enabled: bool, source_active: bool, present_on_server: bool, last_seen_at: ?string, revision: int, pending_revocations: int} */
    private function domainData(Domain $domain): array
    {
        return [
            'id' => $domain->id,
            'name' => $domain->name,
            'ai_enabled' => $domain->ai_enabled,
            'source_active' => $domain->source_active,
            'present_on_server' => $domain->present_on_server,
            'last_seen_at' => $domain->last_seen_at?->toISOString(),
            'revision' => $domain->access_revision,
            'pending_revocations' => $domain->pending_revocations ?? $domain->mailboxes()
                ->where(fn ($query) => $query->where('credential_state', Mailbox::CredentialRevoking)
                    ->orWhere('smtp_credential_state', Mailbox::CredentialRevoking))->count(),
        ];
    }

    /** @return array<string, mixed> */
    private function mailboxData(Mailbox $mailbox, AppSetting $settings): array
    {
        return [
            'id' => $mailbox->id,
            'email' => $mailbox->email,
            'domain_id' => $mailbox->domain_id,
            'domain' => $mailbox->domain->name,
            'ai_enabled' => $mailbox->ai_enabled,
            'effective_access' => $mailbox->hasEffectiveAiAccess($settings),
            'revision' => $mailbox->accessVersion(),
            'credential_status' => $mailbox->ai_enabled && $mailbox->credential_state === Mailbox::CredentialNone
                ? 'pending_authorization'
                : $mailbox->credential_state,
            'allowed_protocols' => $mailbox->credential_protocols ?? [],
            'credential_error' => $mailbox->credential_error,
            'verified_at' => $mailbox->credential_verified_at?->toISOString(),
            'revoked_at' => $mailbox->credential_revoked_at?->toISOString(),
            'smtp_access' => $mailbox->hasApprovedSmtpAccess($settings),
            'smtp_credential_status' => $mailbox->smtp_credential_state,
            'smtp_credential_error' => $mailbox->smtp_credential_error,
            'source_active' => $mailbox->source_active,
            'present_on_server' => $mailbox->present_on_server,
            'last_seen_at' => $mailbox->last_seen_at?->toISOString(),
        ];
    }
}
