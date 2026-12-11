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
    public function __construct(private MailcowService $mailcow, private ImapAuthentication $imap) {}

    public function connect(User $actor, int $id, string $revision): void
    {
        $this->withLock($actor, $id, function () use ($actor, $id, $revision): void {
            $mailbox = Mailbox::query()->with('domain')->findOrFail($id);
            if ($mailbox->accessVersion() !== $revision || ! $mailbox->hasLocalApproval()
                || ! AppSetting::shared()->hasUsableInventory()) {
                throw new AccessSettingsException('Mailbox access changed. Reload settings before retrying.');
            }
            if ($mailbox->hasEffectiveAiAccess() || $mailbox->credential_state === Mailbox::CredentialRevoking) {
                return;
            }

            try {
                $host = $this->mailcow->verifySource($mailbox->email, $mailbox->domain->name, $mailbox->source_created);
                if ($mailbox->credential_marker === null) {
                    $mailbox = $this->startProvisioning($actor, $mailbox, $revision);
                    try {
                        $this->mailcow->createImapAppPassword($mailbox->email, $mailbox->credential_marker, $mailbox->credential_password);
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
                    $current->credential_remote_id = $owned['id'];
                    $current->credential_protocols = $owned['imap_only'] ? ['imap'] : null;
                    if (! $current->hasLocalApproval() || ! $settings->hasUsableInventory()) {
                        $current->requireCredentialRevocation();
                    }
                    $current->save();
                });

                if ($mailbox->credential_state === Mailbox::CredentialRevoking) {
                    $this->revokeLocked($actor, $id);

                    return;
                }
                if (! $owned['imap_only']) {
                    $error = 'Mailcow did not confirm the active IMAP-only restriction.';
                    $this->update($id, function (Mailbox $current) use ($actor, $error): void {
                        $this->saveState($actor, $current, Mailbox::CredentialRevoking, $error);
                    });
                    $this->revokeLocked($actor, $id, $error);

                    return;
                }

                $this->imap->verify($host, $mailbox->email, $mailbox->credential_password);
                $mailbox = $this->update($id, function (Mailbox $current, AppSetting $settings) use ($actor): void {
                    if ($current->credential_state === Mailbox::CredentialRevoking
                        || ! $current->hasLocalApproval() || ! $settings->hasUsableInventory()) {
                        $current->requireCredentialRevocation();

                        return;
                    }

                    $current->credential_verified_at = now();
                    $this->saveState($actor, $current, Mailbox::CredentialConnected);
                });
                if ($mailbox->credential_state === Mailbox::CredentialRevoking) {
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
        if ($mailbox->credential_state !== Mailbox::CredentialRevoking) {
            return;
        }

        try {
            $owned = $this->lookup($mailbox);
            if ($owned !== null) {
                $mailbox = $this->update($id, function (Mailbox $current) use ($owned): void {
                    $current->credential_remote_id = $owned['id'];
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
            } elseif ($mailbox->credential_remote_id === null) {
                throw new MailcowCredentialException('An earlier create may still have reached Mailcow. Retry the lookup or review the attempt in Mailcow.');
            } else {
                $this->checkRevokedSource($mailbox);
            }

            $this->update($id, function (Mailbox $current) use ($actor, $provisioningError): void {
                $this->clearCredential($current);
                $current->credential_revoked_at = now();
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
            $this->mailcow->verifySource($mailbox->email, $mailbox->domain->name, $mailbox->credential_source_created);
        } catch (MailcowCredentialException) {
            throw new MailcowCredentialException('Could not verify removal for the original mailbox. Review the pending revocation in Mailcow.');
        }
    }

    private function startProvisioning(User $actor, Mailbox $mailbox, string $revision): Mailbox
    {
        $marker = 'zaksys-connect-'.bin2hex(random_bytes(16));
        $password = Str::password(48, spaces: false);
        if ($this->mailcow->findAppPassword($mailbox->email, $marker, null, $password) !== null) {
            throw new MailcowCredentialException('A connector identifier is already in use. Retry provisioning.');
        }

        return $this->update($mailbox->id, function (Mailbox $current, AppSetting $settings) use ($actor, $revision, $marker, $password): void {
            if ($current->accessVersion() !== $revision || ! $current->hasLocalApproval()
                || ! $settings->hasUsableInventory() || $current->credential_marker !== null) {
                throw new AccessSettingsException('Mailbox access changed. Reload settings before retrying.');
            }

            $current->credential_version++;
            $current->credential_marker = $marker;
            $current->credential_source_created = $current->source_created;
            $current->credential_password = $password;
            $current->credential_revoked_at = null;
            $this->saveState($actor, $current, Mailbox::CredentialProvisioning);
        });
    }

    /** @return array{id: int, imap_only: bool}|null */
    private function lookup(Mailbox $mailbox): ?array
    {
        return $this->mailcow->findAppPassword(
            $mailbox->email,
            $mailbox->credential_marker,
            $mailbox->credential_remote_id,
            $mailbox->credential_remote_id === null ? $mailbox->credential_password : null,
        );
    }

    private function recordFailure(User $actor, int $id, string $message, bool $discardAttempt = false): void
    {
        $this->update($id, function (Mailbox $mailbox) use ($actor, $message, $discardAttempt): void {
            $state = $mailbox->credential_state === Mailbox::CredentialRevoking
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
        $mailbox->credential_marker = null;
        $mailbox->credential_remote_id = null;
        $mailbox->credential_source_created = null;
        $mailbox->credential_password = null;
        $mailbox->credential_protocols = null;
        $mailbox->credential_verified_at = null;
    }

    private function saveState(User $actor, Mailbox $mailbox, string $state, ?string $error = null): void
    {
        $previous = $mailbox->credential_state;
        $mailbox->credential_state = $state;
        $mailbox->credential_error = $error;
        $mailbox->access_revision++;
        $mailbox->save();
        AccessAuditLog::record($actor, 'mailbox_credential_result', 'mailbox', $mailbox->id, $previous, $error ?? $state);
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
