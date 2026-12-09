<?php

namespace App\Mcp\Tools;

use App\Mcp\Resources\AdminSettingsApp;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Laravel\Mcp\Server\Ui\Enums\Visibility;

#[Name('open_admin_settings')]
#[Title('Open administration settings')]
#[Description('Open the Zaksys Mail Connect connection test card.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
#[RendersApp(AdminSettingsApp::class, [Visibility::Model])]
class OpenAdminSettings extends AdminProfileTool
{
    public function handle(Request $request): ResponseFactory
    {
        return parent::handle($request)->withMeta('ui', ['resourceUri' => AdminSettingsApp::URI]);
    }
}
