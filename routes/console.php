<?php

use App\Models\User;
use App\Services\InteractiveEmail;
use App\Services\MailcowInventory;
use Illuminate\Console\Command;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\Passport;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('mailcow:purge-email-drafts', function (InteractiveEmail $email): int {
    $this->info('Expired email drafts cleared: '.$email->purgeExpiredDrafts());

    return Command::SUCCESS;
})->purpose('Clear expired interactive email drafts on demand');

Artisan::command('mailcow:sync {admin : Active application administrator email for audit attribution}', function (string $admin, MailcowInventory $inventory): int {
    $actor = User::query()->where('email', trim($admin))->first();

    if ($actor === null || Gate::forUser($actor)->denies('active-admin')) {
        $this->error('Pass the email address of an active application administrator.');

        return Command::FAILURE;
    }

    $result = $inventory->refresh($actor);
    $status = $result['inventory'];

    if ($status['error'] !== null) {
        $this->error($status['error']);
        if ($status['last_synced_at'] !== null) {
            $this->line('Last successful sync: '.$status['last_synced_at']);
        }

        return Command::FAILURE;
    }

    $this->info("Mailcow sync complete. Domains: {$result['domain_count']}. Mailboxes: {$result['mailbox_count']}.");
    $this->line('Last successful sync: '.$status['last_synced_at']);

    return Command::SUCCESS;
})->purpose('Fetch Mailcow domains and mailboxes into the application database');

Artisan::command('mcp:revoke {admin : Administrator ID}', function (string $admin): int {
    $client = Passport::client()->newQuery()->find(config('mcp.client_id'));
    if (! $client || ! ctype_digit($admin) || ! User::whereKey($admin)->exists()) {
        $this->error('An existing administrator and a configured OAuth client are required.');

        return 1;
    }

    $client->getConnection()->transaction(function () use ($admin, $client): void {
        $client->newQuery()->whereKey($client->getKey())->lockForUpdate()->firstOrFail();
        $tokens = Passport::token()->newQuery()->where('user_id', $admin)->where('client_id', $client->getKey());

        Passport::refreshToken()->newQuery()->whereIn('access_token_id', (clone $tokens)->select('id'))->update(['revoked' => true]);
        $tokens->update(['revoked' => true]);
        Passport::authCode()->newQuery()->where('user_id', $admin)->where('client_id', $client->getKey())->update(['revoked' => true]);
    });

    Log::info('MCP access revoked.', ['administrator_id' => $admin]);
    $this->info('OAuth grants revoked. The administrator must connect again.');

    return 0;
})->purpose('Revoke an administrator’s Zaksys Mail Connect OAuth grants');
