<?php

namespace App\Models;

use Database\Factories\MailboxFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['email', 'source_created', 'source_active', 'present_on_server', 'last_seen_at'])]
class Mailbox extends Model
{
    public const string CredentialNone = 'none';

    public const string CredentialProvisioning = 'provisioning';

    public const string CredentialConnected = 'connected';

    public const string CredentialBlocked = 'blocked';

    public const string CredentialRevoking = 'revocation_pending';

    /** @use HasFactory<MailboxFactory> */
    use HasFactory;

    protected $attributes = [
        'source_active' => false,
        'ai_enabled' => false,
        'present_on_server' => false,
        'access_revision' => 0,
        'credential_version' => 0,
        'credential_state' => self::CredentialNone,
        'smtp_credential_version' => 0,
        'smtp_credential_state' => self::CredentialNone,
    ];

    protected $hidden = [
        'credential_marker', 'credential_remote_id', 'credential_source_created', 'credential_password',
        'smtp_credential_marker', 'smtp_credential_remote_id', 'smtp_credential_source_created', 'smtp_credential_password',
    ];

    protected function casts(): array
    {
        return [
            'source_active' => 'boolean',
            'ai_enabled' => 'boolean',
            'present_on_server' => 'boolean',
            'last_seen_at' => 'immutable_datetime',
            'access_revision' => 'integer',
            'credential_version' => 'integer',
            'credential_remote_id' => 'integer',
            'credential_password' => 'encrypted',
            'credential_protocols' => 'array',
            'credential_verified_at' => 'immutable_datetime',
            'credential_revoked_at' => 'immutable_datetime',
            'smtp_credential_version' => 'integer',
            'smtp_credential_remote_id' => 'integer',
            'smtp_credential_password' => 'encrypted',
            'smtp_credential_protocols' => 'array',
            'smtp_credential_verified_at' => 'immutable_datetime',
            'smtp_credential_revoked_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Domain, $this> */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    public function isAvailable(): bool
    {
        return $this->present_on_server && $this->source_active;
    }

    public function accessVersion(): string
    {
        return $this->access_revision.':'.$this->domain->access_revision;
    }

    public function hasLocalApproval(): bool
    {
        return $this->isAvailable() && $this->ai_enabled && $this->domain?->allowsAiAccess() === true;
    }

    public function hasEffectiveAiAccess(?AppSetting $settings = null): bool
    {
        return $this->hasVerifiedCredential('imap', $settings ?? AppSetting::shared());
    }

    public function hasApprovedSmtpAccess(AppSetting $settings): bool
    {
        return $this->hasEffectiveAiAccess($settings) && $this->hasVerifiedCredential('smtp', $settings);
    }

    public function hasVerifiedCredential(string $protocol, AppSetting $settings): bool
    {
        return $this->hasLocalApproval()
            && $settings->hasUsableInventory()
            && $this->{self::credentialField($protocol, 'state')} === self::CredentialConnected
            && $this->{self::credentialField($protocol, 'verified_at')} !== null
            && $this->{self::credentialField($protocol, 'marker')} !== null
            && $this->{self::credentialField($protocol, 'remote_id')} !== null
            && $this->{self::credentialField($protocol, 'source_created')} === $this->source_created
            && $this->getRawOriginal(self::credentialField($protocol, 'password')) !== null
            && $this->{self::credentialField($protocol, 'protocols')} === [$protocol];
    }

    public static function credentialField(string $protocol, string $column): string
    {
        return match ($protocol) {
            'imap' => 'credential_'.$column,
            'smtp' => 'smtp_credential_'.$column,
        };
    }

    public function requireCredentialRevocation(?string $protocol = null): void
    {
        foreach ($protocol === null ? ['imap', 'smtp'] : [$protocol] as $name) {
            $state = self::credentialField($name, 'state');
            if ($this->{self::credentialField($name, 'marker')} === null || $this->{$state} === self::CredentialRevoking) {
                continue;
            }

            $this->{$state} = self::CredentialRevoking;
            $this->{self::credentialField($name, 'verified_at')} = null;
            $this->{self::credentialField($name, 'error')} = null;
            $this->access_revision++;
        }
        if ($this->isDirty('access_revision')) {
            $this->save();
        }
    }
}
