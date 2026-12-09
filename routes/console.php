<?php

use App\Models\User;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\Passport;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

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
