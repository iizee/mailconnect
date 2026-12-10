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

    public const string DOMAIN_ACCESS_NOTICE = 'Disabling the domain blocks access to every mailbox and retains individual approvals. Re-enabling it resumes access for still-valid, previously approved mailboxes. New mailboxes require individual approval.';

    /** @return array<string, mixed> */
    public function domains(int $page, int $limit): array
    {
        return DB::transaction(function () use ($page, $limit): array {
            $inventory = AppSetting::shared()->inventoryStatus();
            $domains = Domain::query()->orderBy('name')->simplePaginate($limit, ['*'], 'page', $page);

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
            $inventory = AppSetting::shared()->inventoryStatus();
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
                'mailboxes' => $mailboxes->getCollection()->map($this->mailboxData(...))->all(),
                'next_page' => $mailboxes->hasMorePages() ? $page + 1 : null,
                'inventory' => $inventory,
            ];
        });
    }

    /** @return array<string, mixed> */
    public function setDomain(User $actor, int $id, bool $enabled): array
    {
        return DB::transaction(function () use ($actor, $id, $enabled): array {
            $settings = AppSetting::shared(lockForUpdate: true);
            $domain = Domain::query()->find($id) ?? throw new AccessSettingsException('Domain not found.');

            if ($enabled && ! $domain->isAvailable()) {
                throw new AccessSettingsException('This domain is inactive or missing in Mailcow.');
            }

            $this->changeApproval($settings, $actor, $domain, $enabled);

            return ['domain' => $this->domainData($domain), 'domain_access_notice' => self::DOMAIN_ACCESS_NOTICE];
        });
    }

    /** @return array<string, mixed> */
    public function setMailbox(User $actor, int $id, bool $enabled): array
    {
        return DB::transaction(function () use ($actor, $id, $enabled): array {
            $settings = AppSetting::shared(lockForUpdate: true);
            $mailbox = Mailbox::query()->with('domain')->find($id) ?? throw new AccessSettingsException('Mailbox not found.');

            if ($enabled && ! $mailbox->isAvailable()) {
                throw new AccessSettingsException('This mailbox is inactive or missing in Mailcow.');
            }
            if ($enabled && ! $mailbox->domain?->allowsAiAccess()) {
                throw new AccessSettingsException('Enable AI access for the available parent domain before approving this mailbox.');
            }

            $this->changeApproval($settings, $actor, $mailbox, $enabled);

            return ['mailbox' => $this->mailboxData($mailbox)];
        });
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
        if ($enabled && ($settings->inventory_error !== null || $settings->inventory_synced_at === null)) {
            throw new AccessSettingsException('Refresh Mailcow successfully before enabling access.');
        }

        $previous = $record->ai_enabled;
        if ($previous !== $enabled) {
            $record->ai_enabled = $enabled;
            $record->save();
            $type = $record instanceof Domain ? 'domain' : 'mailbox';
            AccessAuditLog::record($actor, 'set_'.$type.'_access', $type, $record->id, $previous, $enabled);
        }
    }

    /** @return array{id: int, name: string, ai_enabled: bool, source_active: bool, present_on_server: bool, last_seen_at: ?string} */
    private function domainData(Domain $domain): array
    {
        return [
            'id' => $domain->id,
            'name' => $domain->name,
            'ai_enabled' => $domain->ai_enabled,
            'source_active' => $domain->source_active,
            'present_on_server' => $domain->present_on_server,
            'last_seen_at' => $domain->last_seen_at?->toISOString(),
        ];
    }

    /** @return array{id: int, email: string, domain_id: int, domain: string, ai_enabled: bool, effective_access: bool, source_active: bool, present_on_server: bool, last_seen_at: ?string} */
    private function mailboxData(Mailbox $mailbox): array
    {
        return [
            'id' => $mailbox->id,
            'email' => $mailbox->email,
            'domain_id' => $mailbox->domain_id,
            'domain' => $mailbox->domain->name,
            'ai_enabled' => $mailbox->ai_enabled,
            'effective_access' => $mailbox->hasEffectiveAiAccess(),
            'source_active' => $mailbox->source_active,
            'present_on_server' => $mailbox->present_on_server,
            'last_seen_at' => $mailbox->last_seen_at?->toISOString(),
        ];
    }
}
