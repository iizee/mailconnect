<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Services\AccessSettings;
use App\Services\InteractiveEmail;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_sendable_mailboxes')]
#[Title('List sendable mailboxes')]
#[Description('List canonical mailbox addresses currently approved for interactive email sending.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class ListSendableMailboxes extends AdminTool
{
    public function __construct(private InteractiveEmail $email) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'page' => $schema->integer()->min(1)->max(AccessSettings::MAX_PAGE),
            'limit' => $schema->integer()->min(1)->max(AccessSettings::MAX_LIMIT),
        ];
    }

    protected function execute(Request $request, User $admin): ResponseFactory
    {
        $arguments = $request->validate([
            'page' => ['sometimes', 'integer:strict', 'min:1', 'max:'.AccessSettings::MAX_PAGE],
            'limit' => ['sometimes', 'integer:strict', 'min:1', 'max:'.AccessSettings::MAX_LIMIT],
        ]);

        return Response::structured($this->email->sendableMailboxes($arguments['page'] ?? 1, $arguments['limit'] ?? AccessSettings::DEFAULT_LIMIT));
    }
}
