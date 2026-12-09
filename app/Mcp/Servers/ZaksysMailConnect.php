<?php

namespace App\Mcp\Servers;

use App\Mcp\Resources\AdminSettingsApp;
use App\Mcp\Tools\GetAdminProfile;
use App\Mcp\Tools\OpenAdminSettings;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Zaksys Mail Connect')]
#[Version('0.1.2')]
#[Instructions('Use open_admin_settings to show the administrator connection test.')]
class ZaksysMailConnect extends Server
{
    protected array $tools = [
        GetAdminProfile::class,
        OpenAdminSettings::class,
    ];

    protected array $resources = [
        AdminSettingsApp::class,
    ];
}
