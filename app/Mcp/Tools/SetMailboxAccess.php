<?php

namespace App\Mcp\Tools;

use App\Mcp\Resources\AdminSettingsApp;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Laravel\Mcp\Server\Ui\Enums\Visibility;

#[Name('set_mailbox_access')]
#[Title('Set mailbox access')]
#[Description('Authorize and verify one IMAP-only Mailcow credential, disable and revoke the owned credential, or retry a pending revocation. Enabling requires an active, approved domain, an active mailbox and confirmation of the Mailcow app-password permission.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld]
#[RendersApp(AdminSettingsApp::class, [Visibility::App])]
class SetMailboxAccess extends SetAccessTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'revision' => $schema->string()->max(32)->required(),
            'acl_confirmed' => $schema->boolean(),
            'retry_revocation' => $schema->boolean(),
        ];
    }

    protected function accessRules(): array
    {
        return [
            'revision' => ['required', 'string', 'max:32', 'regex:/\A\d+:\d+\z/'],
            'acl_confirmed' => ['sometimes', 'boolean:strict'],
            'retry_revocation' => ['sometimes', 'boolean:strict'],
        ];
    }

    protected function update(User $admin, array $arguments): array
    {
        return $this->settings->setMailbox(
            $admin,
            $arguments['id'],
            $arguments['enabled'],
            $arguments['revision'],
            $arguments['acl_confirmed'] ?? false,
            $arguments['retry_revocation'] ?? false,
        );
    }
}
