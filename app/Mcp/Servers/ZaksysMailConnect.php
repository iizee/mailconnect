<?php

namespace App\Mcp\Servers;

use App\Mcp\Resources\AdminSettingsApp;
use App\Mcp\Resources\EmailConfirmationApp;
use App\Mcp\Tools\GetAdminProfile;
use App\Mcp\Tools\GetGlobalSettings;
use App\Mcp\Tools\ListDomains;
use App\Mcp\Tools\ListMailboxes;
use App\Mcp\Tools\ListSendableMailboxes;
use App\Mcp\Tools\OpenAdminSettings;
use App\Mcp\Tools\PrepareEmail;
use App\Mcp\Tools\RefreshMailcowInventory;
use App\Mcp\Tools\SendPreparedEmail;
use App\Mcp\Tools\SetDomainAccess;
use App\Mcp\Tools\SetMailboxAccess;
use App\Mcp\Tools\SetMailboxSmtpAccess;
use App\Mcp\Tools\UpdateGlobalSettings;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Zaksys Mail Connect')]
#[Version('0.2.2')]
#[Instructions('Use open_admin_settings for administration. When the user explicitly requests sending a new email, use list_sendable_mailboxes to resolve the sender and prepare_email to show the exact draft. Ask the user to review and submit it using the app.')]
class ZaksysMailConnect extends Server
{
    protected array $tools = [
        GetAdminProfile::class,
        OpenAdminSettings::class,
        ListDomains::class,
        ListMailboxes::class,
        RefreshMailcowInventory::class,
        SetDomainAccess::class,
        SetMailboxAccess::class,
        SetMailboxSmtpAccess::class,
        GetGlobalSettings::class,
        UpdateGlobalSettings::class,
        ListSendableMailboxes::class,
        PrepareEmail::class,
        SendPreparedEmail::class,
    ];

    protected array $resources = [
        AdminSettingsApp::class,
        EmailConfirmationApp::class,
    ];
}
