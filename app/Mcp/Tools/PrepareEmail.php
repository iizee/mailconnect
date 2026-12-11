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
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Laravel\Mcp\Server\Ui\Enums\Visibility;

#[Name('prepare_email')]
#[Title('Prepare email for review')]
#[Description('After the user explicitly asks to send a new email, prepare the exact sender, recipients, subject and complete plain-text body for them to review and confirm in the app. A new preview supersedes the prior unsent preview. This tool does not send email.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
#[RendersApp(EmailConfirmationApp::class, [Visibility::Model])]
class PrepareEmail extends AdminTool
{
    public function __construct(private InteractiveEmail $email) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->max(254)->required(),
            'to' => $schema->array()->items($schema->string()->max(254))->min(1)->max(InteractiveEmail::MAX_RECIPIENTS)->required(),
            'subject' => $schema->string()->max(InteractiveEmail::MAX_SUBJECT)->required(),
            'body' => $schema->string()->max(InteractiveEmail::MAX_BODY)->required(),
        ];
    }

    protected function execute(Request $request, User $admin): ResponseFactory
    {
        $arguments = $request->validate([
            'from' => ['required', 'string', 'max:254'],
            'to' => ['required', 'array', 'list', 'min:1', 'max:'.InteractiveEmail::MAX_RECIPIENTS],
            'to.*' => ['required', 'string', 'max:254'],
            'subject' => ['required', 'string', 'max:'.InteractiveEmail::MAX_SUBJECT],
            'body' => ['required', 'string', 'max:'.InteractiveEmail::MAX_BODY],
        ]);
        $prepared = $this->email->prepare($admin, $arguments['from'], $arguments['to'], $arguments['subject'], $arguments['body']);

        return Response::structured($prepared['preview'])->withMeta([
            'ui' => ['resourceUri' => EmailConfirmationApp::URI],
            'confirmation' => $prepared['confirmation'],
        ]);
    }
}
