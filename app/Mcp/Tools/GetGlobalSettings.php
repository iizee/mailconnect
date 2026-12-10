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

#[Name('get_global_settings')]
#[Title('Get global settings')]
#[Description('Read the shared notification email configuration.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
#[RendersApp(AdminSettingsApp::class, [Visibility::App])]
class GetGlobalSettings extends AdminTool
{
    public function __construct(private AccessSettings $settings) {}

    public function outputSchema(JsonSchema $schema): array
    {
        return ['notification_email' => $schema->string()->format('email')->nullable()->required()];
    }

    protected function execute(Request $request, User $admin): ResponseFactory
    {
        return Response::structured($this->settings->globalSettings());
    }
}
