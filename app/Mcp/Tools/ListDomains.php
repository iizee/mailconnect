<?php

namespace App\Mcp\Tools;

use App\Mcp\Resources\AdminSettingsApp;
use App\Models\User;
use App\Services\AccessSettings;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Laravel\Mcp\Server\Ui\Enums\Visibility;

#[Name('list_domains')]
#[Title('List domains')]
#[Description('List discovered domains alphabetically with their source and local approval states.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
#[RendersApp(AdminSettingsApp::class, [Visibility::App])]
class ListDomains extends InventoryListTool
{
    protected function execute(Request $request, User $admin): ResponseFactory
    {
        $arguments = $request->validate($this->paginationRules());

        return Response::structured($this->settings->domains($arguments['page'] ?? 1, $arguments['limit'] ?? AccessSettings::DEFAULT_LIMIT));
    }
}
