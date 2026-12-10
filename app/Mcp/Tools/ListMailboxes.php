<?php

namespace App\Mcp\Tools;

use App\Mcp\Resources\AdminSettingsApp;
use App\Models\User;
use App\Services\AccessSettings;
use Illuminate\Contracts\JsonSchema\JsonSchema;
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

#[Name('list_mailboxes')]
#[Title('List mailboxes')]
#[Description('List discovered mailboxes by email address with their source, individual approval, and effective access states.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
#[RendersApp(AdminSettingsApp::class, [Visibility::App])]
class ListMailboxes extends InventoryListTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'domain_id' => $schema->integer()->min(1)->description('Filter by the domain ID from list_domains.'),
            'search' => $schema->string()->max(254)->description('Case-insensitive email substring.'),
        ];
    }

    protected function execute(Request $request, User $admin): ResponseFactory
    {
        $arguments = $request->validate([
            ...$this->paginationRules(),
            'domain_id' => ['sometimes', 'integer:strict', 'min:1'],
            'search' => ['sometimes', 'string', 'max:254'],
        ]);

        return Response::structured($this->settings->mailboxes(
            $arguments['page'] ?? 1,
            $arguments['limit'] ?? AccessSettings::DEFAULT_LIMIT,
            $arguments['domain_id'] ?? null,
            $arguments['search'] ?? null,
        ));
    }
}
