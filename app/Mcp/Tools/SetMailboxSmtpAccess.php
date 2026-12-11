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

#[Name('set_mailbox_smtp_access')]
#[Title('Set mailbox SMTP access')]
#[Description('Authorize and verify an SMTP-only app password for a connected mailbox, or revoke the connector-owned SMTP credential. This never submits an email.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld]
#[RendersApp(AdminSettingsApp::class, [Visibility::App])]
class SetMailboxSmtpAccess extends SetAccessTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'revision' => $schema->string()->max(32)->required(),
            'acl_confirmed' => $schema->boolean(),
        ];
    }

    protected function accessRules(): array
    {
        return [
            'revision' => ['required', 'string', 'max:32', 'regex:/\A\d+:\d+\z/'],
            'acl_confirmed' => ['sometimes', 'boolean:strict'],
        ];
    }

    protected function update(User $admin, array $arguments): array
    {
        return $this->settings->setMailboxSmtp($admin, $arguments['id'], $arguments['enabled'], $arguments['revision'], $arguments['acl_confirmed'] ?? false);
    }
}
