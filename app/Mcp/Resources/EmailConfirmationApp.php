<?php

namespace App\Mcp\Resources;

use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;

#[Title('Review email')]
#[Description('Review the exact message and explicitly confirm sending it.')]
class EmailConfirmationApp extends AdminSettingsApp
{
    public const URI = 'ui://zaksys/email-confirmation-v1.html';

    protected string $uri = self::URI;

    protected function viewName(): string
    {
        return 'mcp.email-confirmation-app';
    }
}
