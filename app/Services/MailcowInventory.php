<?php

namespace App\Services;

use App\Exceptions\MailcowDiscoveryException;
use App\Models\AccessAuditLog;
use App\Models\AppSetting;
use App\Models\Domain;
use App\Models\Mailbox;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class MailcowInventory
{
    public function __construct(private MailcowService $mailcow) {}

    /**
     * @return array{
     *     inventory: array{status: string, last_synced_at: ?string, error: ?string},
     *     domain_count: int,
     *     mailbox_count: int
     * }
     */
    public function refresh(User $actor): array
    {
        return DB::transaction(function () use ($actor): array {
            $settings = AppSetting::shared(lockForUpdate: true);

            try {
                $snapshot = $this->mailcow->snapshot();
            } catch (MailcowDiscoveryException $exception) {
                $settings->inventory_error = $exception->getMessage();
                $settings->save();

                return $this->summary($settings);
            }

            $seenAt = now();
            $domains = Domain::all()->toBase()->keyBy('name');
            foreach ($snapshot['domains'] as $name => $active) {
                $domain = $domains->get($name) ?? new Domain(['name' => $name]);
                $domain->fill(['source_active' => $active, 'present_on_server' => true, 'last_seen_at' => $seenAt]);
                $this->saveSourceState($domain);
                $domains->put($name, $domain);
            }
            foreach ($domains->except(array_keys($snapshot['domains'])) as $domain) {
                $this->markMissing($domain, $actor);
            }

            $mailboxes = Mailbox::all()->toBase()->keyBy('email');
            foreach ($snapshot['mailboxes'] as $email => $source) {
                $mailbox = $mailboxes->get($email) ?? new Mailbox(['email' => $email]);
                $replaced = $source['created'] !== null && $mailbox->source_created !== null
                    && $source['created'] !== $mailbox->source_created;
                if ($replaced) {
                    $this->revokeApproval($mailbox, $actor, 'source_replaced');
                }

                $mailbox->domain()->associate($domains->get($source['domain']));
                $mailbox->fill([
                    'source_active' => $source['active'],
                    'source_created' => $source['created'] ?? $mailbox->source_created,
                    'present_on_server' => true,
                    'last_seen_at' => $seenAt,
                ]);
                $this->saveSourceState($mailbox);
                if ($replaced || ! $mailbox->isAvailable() || ! $mailbox->domain->isAvailable()) {
                    $mailbox->requireCredentialRevocation();
                }
            }
            foreach ($mailboxes->except(array_keys($snapshot['mailboxes'])) as $mailbox) {
                $this->markMissing($mailbox, $actor);
            }

            $settings->inventory_synced_at = $seenAt;
            $settings->inventory_error = null;
            $settings->save();

            return $this->summary($settings);
        });
    }

    /** @return array{inventory: array{status: string, last_synced_at: ?string, error: ?string}, domain_count: int, mailbox_count: int} */
    private function summary(AppSetting $settings): array
    {
        return [
            'inventory' => $settings->inventoryStatus(),
            'domain_count' => Domain::query()->where('present_on_server', true)->count(),
            'mailbox_count' => Mailbox::query()->where('present_on_server', true)->count(),
        ];
    }

    private function markMissing(Domain|Mailbox $record, User $actor): void
    {
        $this->revokeApproval($record, $actor, 'source_missing');
        $record->fill(['source_active' => false, 'present_on_server' => false]);
        $this->saveSourceState($record);
        if ($record instanceof Mailbox) {
            $record->requireCredentialRevocation();
        }
    }

    private function saveSourceState(Domain|Mailbox $record): void
    {
        if ($record->isDirty(['ai_enabled', 'source_active', 'present_on_server', 'source_created', 'domain_id'])) {
            $record->access_revision++;
        }
        $record->save();
    }

    private function revokeApproval(Domain|Mailbox $record, User $actor, string $action): void
    {
        if ($record->ai_enabled) {
            AccessAuditLog::record($actor, $action, $record instanceof Domain ? 'domain' : 'mailbox', $record->id, true, false);
            $record->ai_enabled = false;
        }
    }
}
