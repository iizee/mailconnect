<?php

namespace App\Mcp\Tools;

use App\Mcp\Resources\AdminSettingsApp;
use App\Models\User;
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

#[Name('refresh_mailcow_inventory')]
#[Title('Refresh Mailcow inventory')]
#[Description('Read current domains and mailboxes from Mailcow and reconcile the saved local inventory.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsOpenWorld]
#[RendersApp(AdminSettingsApp::class, [Visibility::App])]
class RefreshMailcowInventory extends AdminTool
{
    public function __construct(private MailcowInventory $inventory) {}

    protected function execute(Request $request, User $admin): ResponseFactory
    {
        $summary = $this->inventory->refresh($admin);

        if ($summary['inventory']['error'] !== null) {
            return (new ResponseFactory(Response::error($summary['inventory']['error'])))->withStructuredContent($summary);
        }

        return Response::structured($summary);
    }
}
