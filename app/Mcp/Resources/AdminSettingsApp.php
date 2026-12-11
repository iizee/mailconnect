<?php

namespace App\Mcp\Resources;

use Illuminate\Support\Facades\Vite;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\AppResource;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Ui\AppMeta;

#[Title('Zaksys Mail Connect')]
#[Description('Manage mailbox approvals and shared settings inside ChatGPT.')]
class AdminSettingsApp extends AppResource
{
    public const URI = 'ui://zaksys/admin-settings-v3.html';

    protected string $uri = self::URI;

    public function appMeta(): AppMeta
    {
        return AppMeta::make()->withoutDomain();
    }

    public function handle(Request $request): Response
    {
        return Response::view($this->viewName(), [
            'title' => $this->title(),
            'styles' => Vite::content('resources/css/app.css', 'build-mcp'),
            'script' => str_ireplace('</script', '<\\/script', Vite::content('resources/js/mcp-ui/main.tsx', 'build-mcp')),
        ]);
    }

    protected function viewName(): string
    {
        return 'mcp.admin-settings-app';
    }
}
