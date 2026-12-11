<?php

namespace App\Mcp\Tools;

use App\Mcp\Resources\EmailConfirmationApp;
use App\Models\User;
use App\Services\InteractiveEmail;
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

#[Name('send_prepared_email')]
#[Title('Send reviewed email')]
#[Description('Submit the exact prepared email through Mailcow after the user selects Confirm and send in the app. This is an external write.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld]
#[RendersApp(EmailConfirmationApp::class, [Visibility::App])]
class SendPreparedEmail extends AdminTool
{
    public function __construct(private InteractiveEmail $email) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'action_reference' => $schema->string()->format('uuid')->required(),
            'confirmation' => $schema->string()->min(64)->max(64)->required(),
        ];
    }

    protected function execute(Request $request, User $admin): ResponseFactory
    {
        $arguments = $request->validate([
            'action_reference' => ['required', 'string', 'uuid'],
            'confirmation' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);

        return Response::structured($this->email->confirm($admin, $arguments['action_reference'], $arguments['confirmation']));
    }
}
