<?php

namespace App\Services;

use App\Exceptions\AccessSettingsException;
use App\Exceptions\MailcowCredentialException;
use App\Models\AccessAuditLog;
use App\Models\AppSetting;
use App\Models\Mailbox;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MailboxCredentials
{
    protected const string Protocol = 'imap';

    public function __construct(private MailcowService $mailcow, private ImapAuthentication $imap) {}

    private function field(string $column): string
    {
        return Mailbox::credentialField(static::Protocol, $column);
    }

    protected function approvalAllowsProvisioning(Mailbox $mailbox, AppSetting $settings): bool
    {
        return $mailbox->hasLocalApproval() && $settings->hasUsableInventory();
    }

    protected function verify(string $host, Mailbox $mailbox): void
    {
        $this->imap->verify($host, $mailbox->email, $mailbox->credential_password);
    }

    public function connect(User $actor, int $id, string $revision): void
    {
        $this->withLock($actor, $id, function () use ($actor, $id, $revision): void {
            $mailbox = Mailbox::query()->with('domain')->findOrFail($id);
            $settings = AppSetting::shared();
            if ($mailbox->accessVersion() !== $revision || ! $this->approvalAllowsProvisioning($mailbox, $settings)) {
                throw new AccessSettingsException('Mailbox access changed. Reload settings before retrying.');
            }
            if ($mailbox->hasVerifiedCredential(static::Protocol, $settings) || $mailbox->{$this->field('state')} === Mailbox::CredentialRevoking) {
                return;
            }

            try {
                $host = $this->mailcow->verifySource($mailbox->email, $mailbox->domain->name, $mailbox->source_created);
                if ($mailbox->{$this->field('marker')} === null) {
                    $mailbox = $this->startProvisioning($actor, $mailbox, $revision);
                    try {
                        $this->mailcow->createAppPassword($mailbox->email, $mailbox->{$this->field('marker')}, $mailbox->{$this->field('password')}, static::Protocol);
                    } catch (MailcowCredentialException $exception) {
                        if ($exception->definitelyRejected) {
                            $this->recordFailure($actor, $id, $exception->getMessage(), discardAttempt: true);

                            return;
                        }

                        $uncertainCreate = $exception;
                    }
                }

                $owned = $this->lookup($mailbox);
                if ($owned === null) {
                    throw $uncertainCreate ?? new MailcowCredentialException('The previous create could not be reconciled. Retry the lookup or review the attempt in Mailcow.');
                }

                $mailbox = $this->update($id, function (Mailbox $current, AppSetting $settings) use ($owned): void {
                    $current->{$this->field('remote_id')} = $owned['id'];
                    $current->{$this->field('protocols')} = $owned['protocol_only'] ? [static::Protocol] : null;
                    if (! $this->approvalAllowsProvisioning($current, $settings)) {
                        $current->requireCredentialRevocation(static::Protocol);
                    }
                    $current->save();
                });

                if ($mailbox->{$this->field('state')} === Mailbox::CredentialRevoking) {
                    $this->revokeLocked($actor, $id);

                    return;
                }
                if (! $owned['protocol_only']) {
                    $error = 'Mailcow did not confirm the active '.strtoupper(static::Protocol).'-only restriction.';
                    $this->update($id, function (Mailbox $current) use ($actor, $error): void {
                        $this->saveState($actor, $current, Mailbox::CredentialRevoking, $error);
                    });
                    $this->revokeLocked($actor, $id, $error);

                    return;
                }

                $this->verify($host, $mailbox);
                $mailbox = $this->update($id, function (Mailbox $current, AppSetting $settings) use ($actor): void {
                    if ($current->{$this->field('state')} === Mailbox::CredentialRevoking
                        || ! $this->approvalAllowsProvisioning($current, $settings)) {
                        $current->requireCredentialRevocation(static::Protocol);

                        return;
                    }

                    $current->{$this->field('verified_at')} = now();
                    $this->saveState($actor, $current, Mailbox::CredentialConnected);
                });
                if ($mailbox->{$this->field('state')} === Mailbox::CredentialRevoking) {
                    $this->revokeLocked($actor, $id);
                }
            } catch (MailcowCredentialException $exception) {
                $this->recordFailure($actor, $id, $exception->getMessage());
            }
        });
    }

    public function revoke(User $actor, int $id): void
    {
        $this->withLock($actor, $id, fn () => $this->revokeLocked($actor, $id), allowPending: true);
    }

    private function revokeLocked(User $actor, int $id, ?string $provisioningError = null): void
    {
        $mailbox = Mailbox::query()->findOrFail($id);
        if ($mailbox->{$this->field('state')} !== Mailbox::CredentialRevoking) {
            return;
        }

        try {
            $owned = $this->lookup($mailbox);
            if ($owned !== null) {
                $mailbox = $this->update($id, function (Mailbox $current) use ($owned): void {
                    $current->{$this->field('remote_id')} = $owned['id'];
                    $current->save();
                });

                try {
                    $this->mailcow->deleteAppPassword($owned['id']);
                } catch (MailcowCredentialException $exception) {
                    if ($exception->definitelyRejected || $this->lookup($mailbox) !== null) {
                        throw $exception;
                    }
                    $this->checkRevokedSource($mailbox);
                }
            } elseif ($mailbox->{$this->field('remote_id')} === null) {
                throw new MailcowCredentialException('An earlier create may still have reached Mailcow. Retry the lookup or review the attempt in Mailcow.');
            } else {
                $this->checkRevokedSource($mailbox);
            }

            $this->update($id, function (Mailbox $current) use ($actor, $provisioningError): void {
                $this->clearCredential($current);
                $current->{$this->field('revoked_at')} = now();
                $state = $provisioningError !== null ? Mailbox::CredentialBlocked : Mailbox::CredentialNone;
                $this->saveState($actor, $current, $state, $provisioningError);
            });
        } catch (MailcowCredentialException $exception) {
            $this->recordFailure($actor, $id, $exception->getMessage());
        }
    }

    private function checkRevokedSource(Mailbox $mailbox): void
    {
        try {
            $this->mailcow->verifySource($mailbox->email, $mailbox->domain->name, $mailbox->{$this->field('source_created')});
        } catch (MailcowCredentialException) {
            throw new MailcowCredentialException('Could not verify removal for the original mailbox. Review the pending revocation in Mailcow.');
        }
    }

    private function startProvisioning(User $actor, Mailbox $mailbox, string $revision): Mailbox
    {
        $marker = (static::Protocol === 'smtp' ? 'zaksys-connect-smtp-' : 'zaksys-connect-').bin2hex(random_bytes(16));
        $password = Str::password(48, spaces: false);
        if ($this->mailcow->findAppPassword($mailbox->email, $marker, null, $password, static::Protocol) !== null) {
            throw new MailcowCredentialException('A connector identifier is already in use. Retry provisioning.');
        }

        return $this->update($mailbox->id, function (Mailbox $current, AppSetting $settings) use ($actor, $revision, $marker, $password): void {
            if ($current->accessVersion() !== $revision || ! $this->approvalAllowsProvisioning($current, $settings)
                || $current->{$this->field('marker')} !== null) {
                throw new AccessSettingsException('Mailbox access changed. Reload settings before retrying.');
            }

            $current->{$this->field('version')}++;
            $current->{$this->field('marker')} = $marker;
            $current->{$this->field('source_created')} = $current->source_created;
            $current->{$this->field('password')} = $password;
            $current->{$this->field('revoked_at')} = null;
            $this->saveState($actor, $current, Mailbox::CredentialProvisioning);
        });
    }

    /** @return array{id: int, protocol_only: bool}|null */
    private function lookup(Mailbox $mailbox): ?array
    {
        return $this->mailcow->findAppPassword(
            $mailbox->email,
            $mailbox->{$this->field('marker')},
            $mailbox->{$this->field('remote_id')},
            $mailbox->{$this->field('remote_id')} === null ? $mailbox->{$this->field('password')} : null,
            static::Protocol,
        );
    }

    private function recordFailure(User $actor, int $id, string $message, bool $discardAttempt = false): void
    {
        $this->update($id, function (Mailbox $mailbox) use ($actor, $message, $discardAttempt): void {
            $state = $mailbox->{$this->field('state')} === Mailbox::CredentialRevoking
                ? Mailbox::CredentialRevoking
                : Mailbox::CredentialBlocked;
            if ($discardAttempt) {
                $this->clearCredential($mailbox);
                if ($state === Mailbox::CredentialRevoking) {
                    $this->saveState($actor, $mailbox, Mailbox::CredentialNone);

                    return;
                }
            }
            $this->saveState($actor, $mailbox, $state, $message);
        });
    }

    private function clearCredential(Mailbox $mailbox): void
    {
        $mailbox->{$this->field('marker')} = null;
        $mailbox->{$this->field('remote_id')} = null;
        $mailbox->{$this->field('source_created')} = null;
        $mailbox->{$this->field('password')} = null;
        $mailbox->{$this->field('protocols')} = null;
        $mailbox->{$this->field('verified_at')} = null;
    }

    private function saveState(User $actor, Mailbox $mailbox, string $state, ?string $error = null): void
    {
        $previous = $mailbox->{$this->field('state')};
        $mailbox->{$this->field('state')} = $state;
        $mailbox->{$this->field('error')} = $error;
        $mailbox->access_revision++;
        $mailbox->save();
        $action = static::Protocol === 'smtp' ? 'smtp_credential_result' : 'mailbox_credential_result';
        AccessAuditLog::record($actor, $action, 'mailbox', $mailbox->id, $previous, $error ?? $state);
    }

    /** @param Closure(Mailbox, AppSetting): void $change */
    private function update(int $id, Closure $change): Mailbox
    {
        return DB::transaction(function () use ($id, $change): Mailbox {
            $settings = AppSetting::shared(lockForUpdate: true);
            $mailbox = Mailbox::query()->with('domain')->findOrFail($id);
            $change($mailbox, $settings);

            return $mailbox;
        });
    }

    private function withLock(User $actor, int $id, Closure $operation, bool $allowPending = false): void
    {
        try {
            $acquired = Cache::store('database')->lock('zaksys:mailbox-credential:'.$id, 120)->get(function () use ($actor, $id, $operation): bool {
                try {
                    $operation();
                } catch (QueryException|DecryptException) {
                    // The durable marker survives a failed final save, so a retry can reconcile it.
                    $this->recordFailure($actor, $id, 'Credential processing was interrupted. Reload and retry to reconcile with Mailcow.');
                }

                return true;
            });
        } catch (QueryException) {
            throw new AccessSettingsException('Credential status could not be saved. Reload settings and retry to reconcile with Mailcow.');
        }

        if (! $acquired && ! $allowPending) {
            throw new AccessSettingsException('A credential operation is already running for this mailbox. Reload its status before retrying.');
        }
    }
}
