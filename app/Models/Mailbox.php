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
    ];

    protected $hidden = [
        'credential_marker', 'credential_remote_id', 'credential_source_created', 'credential_password',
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
        return $this->hasLocalApproval()
            && ($settings ?? AppSetting::shared())->hasUsableInventory()
            && $this->credential_state === self::CredentialConnected
            && $this->credential_verified_at !== null
            && $this->credential_marker !== null
            && $this->credential_remote_id !== null
            && $this->credential_source_created === $this->source_created
            && $this->getRawOriginal('credential_password') !== null
            && $this->credential_protocols === ['imap'];
    }

    public function requireCredentialRevocation(): void
    {
        if ($this->credential_marker !== null && $this->credential_state !== self::CredentialRevoking) {
            $this->credential_state = self::CredentialRevoking;
            $this->credential_verified_at = null;
            $this->credential_error = null;
            $this->access_revision++;
            $this->save();
        }
    }
}
