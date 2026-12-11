<?php

namespace App\Mcp\Tools;

use App\Mcp\Resources\AdminSettingsApp;
use App\Models\User;
use App\Services\AccessSettings;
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

#[Name('set_domain_access')]
#[Title('Set domain access')]
#[Description('Enable a domain and optionally reconnect the selected, previously approved mailboxes. Disabling a domain denies access immediately and revokes owned Mailcow credentials in bounded batches while retaining individual approvals.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld]
#[RendersApp(AdminSettingsApp::class, [Visibility::App])]
class SetDomainAccess extends SetAccessTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            ...parent::schema($schema),
            'revision' => $schema->integer()->min(0)->required(),
            'reconnect' => $schema->array()->max(AccessSettings::DOMAIN_BATCH_LIMIT)->items($schema->object([
                'id' => $schema->integer()->min(1)->required(),
                'revision' => $schema->string()->max(32)->required(),
            ])),
            'acl_confirmed' => $schema->boolean(),
        ];
    }

    protected function accessRules(): array
    {
        return [
            'revision' => ['required', 'integer:strict', 'min:0'],
            'reconnect' => ['sometimes', 'array', 'list', 'max:'.AccessSettings::DOMAIN_BATCH_LIMIT],
            'reconnect.*' => ['required', 'array:id,revision'],
            'reconnect.*.id' => ['required', 'integer:strict', 'min:1', 'distinct'],
            'reconnect.*.revision' => ['required', 'string', 'max:32', 'regex:/\A\d+:\d+\z/'],
            'acl_confirmed' => ['sometimes', 'boolean:strict'],
        ];
    }

    protected function update(User $admin, array $arguments): array
    {
        return $this->settings->setDomain(
            $admin,
            $arguments['id'],
            $arguments['enabled'],
            $arguments['revision'],
            $arguments['reconnect'] ?? [],
            $arguments['acl_confirmed'] ?? false,
        );
    }
}
