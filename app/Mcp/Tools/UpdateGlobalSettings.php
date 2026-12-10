<?php

namespace App\Mcp\Tools;

use App\Exceptions\AccessSettingsException;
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
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Laravel\Mcp\Server\Ui\Enums\Visibility;

#[Name('update_global_settings')]
#[Title('Update global settings')]
#[Description('Set or clear the shared notification email address as configuration only.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld(false)]
#[RendersApp(AdminSettingsApp::class, [Visibility::App])]
class UpdateGlobalSettings extends AdminTool
{
    public function __construct(private AccessSettings $settings) {}

    public function schema(JsonSchema $schema): array
    {
        return ['notification_email' => $schema->string()->format('email')->max(254)->nullable()->required()];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return ['notification_email' => $schema->string()->format('email')->nullable()->required()];
    }

    protected function execute(Request $request, User $admin): ResponseFactory
    {
        $arguments = $request->validate(['notification_email' => ['present', 'nullable', 'string', 'max:254', 'email:rfc']]);
        $email = $arguments['notification_email'];
        if ($email !== null && trim($email) === '') {
            throw new AccessSettingsException('Enter a valid notification email or null to clear it.');
        }

        return Response::structured($this->settings->updateNotificationEmail($admin, $email));
    }
}
