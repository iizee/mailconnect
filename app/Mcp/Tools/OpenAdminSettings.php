<?php

namespace App\Mcp\Tools;

use App\Mcp\Resources\AdminSettingsApp;
use App\Models\User;
use App\Services\AccessSettings;
use App\Services\MailcowInventory;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Laravel\Mcp\Server\Ui\Enums\Visibility;

#[Name('open_admin_settings')]
#[Title('Open administration settings')]
#[Description('Open the administration settings app and refresh the Mailcow inventory before returning its status and counts.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsOpenWorld]
#[RendersApp(AdminSettingsApp::class, [Visibility::Model])]
class OpenAdminSettings extends AdminTool
{
    public function __construct(private MailcowInventory $inventory) {}

    protected function execute(Request $request, User $admin): ResponseFactory
    {
        return Response::structured([
            'displayName' => $admin->name,
            ...$this->inventory->refresh($admin),
            'domain_access_notice' => AccessSettings::DOMAIN_ACCESS_NOTICE,
        ])->withMeta('ui', ['resourceUri' => AdminSettingsApp::URI]);
    }
}
