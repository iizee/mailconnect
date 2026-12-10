<?php

namespace App\Mcp\Tools;

use App\Mcp\Resources\AdminSettingsApp;
use App\Models\User;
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
#[Description('Set the local AI approval for one mailbox. Enabling requires an active, approved domain and active mailbox.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld(false)]
#[RendersApp(AdminSettingsApp::class, [Visibility::App])]
class SetMailboxAccess extends SetAccessTool
{
    protected function update(User $admin, int $id, bool $enabled): array
    {
        return $this->settings->setMailbox($admin, $id, $enabled);
    }
}
