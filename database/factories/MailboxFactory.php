<?php

namespace Database\Factories;

use App\Models\Domain;
use App\Models\Mailbox;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Mailbox> */
class MailboxFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'domain_id' => Domain::factory(),
            'email' => fn (array $attributes): string => fake()->unique()->userName().'@'.Domain::query()->findOrFail($attributes['domain_id'])->name,
            'source_active' => true,
            'present_on_server' => true,
            'last_seen_at' => now(),
        ];
    }

    public function withVerifiedSmtp(int $remoteId = 21): static
    {
        return $this->state(fn (): array => [
            'ai_enabled' => true,
            'source_created' => '2025-03-01 12:00:00',
            'credential_state' => Mailbox::CredentialConnected,
            'credential_marker' => 'imap-example-'.$remoteId,
            'credential_remote_id' => $remoteId + 100,
            'credential_source_created' => '2025-03-01 12:00:00',
            'credential_password' => 'fixture-imap-'.$remoteId,
            'credential_protocols' => ['imap'],
            'credential_verified_at' => now(),
            'smtp_credential_state' => Mailbox::CredentialConnected,
            'smtp_credential_marker' => 'smtp-example-'.$remoteId,
            'smtp_credential_remote_id' => $remoteId,
            'smtp_credential_source_created' => '2025-03-01 12:00:00',
            'smtp_credential_password' => 'fixture-smtp-'.$remoteId,
            'smtp_credential_protocols' => ['smtp'],
            'smtp_credential_verified_at' => now(),
        ]);
    }
}
