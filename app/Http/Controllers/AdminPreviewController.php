<?php

namespace App\Http\Controllers;

use App\Mcp\Tools\GetAdminProfile;
use App\Mcp\Tools\GetGlobalSettings;
use App\Mcp\Tools\ListDomains;
use App\Mcp\Tools\ListMailboxes;
use App\Mcp\Tools\RefreshMailcowInventory;
use App\Mcp\Tools\SetDomainAccess;
use App\Mcp\Tools\SetMailboxAccess;
use App\Mcp\Tools\SetMailboxSmtpAccess;
use App\Mcp\Tools\UpdateGlobalSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request as ToolRequest;
use Laravel\Mcp\Response as ToolResponse;
use Laravel\Mcp\ResponseFactory;

class AdminPreviewController extends Controller
{
    public function show(Request $request): Response|RedirectResponse
    {
        abort_unless(app()->isLocal(), 404);

        if ($request->user() === null) {
            return redirect()->guest(route('login'));
        }

        Gate::authorize('active-admin');

        return response()->view('auth.ui-preview')->header('Cache-Control', 'no-store');
    }

    public function call(Request $request, string $tool): JsonResponse
    {
        abort_unless(app()->isLocal(), 404);
        abort_if($request->user() === null, 401);
        Gate::authorize('active-admin');

        $toolClass = match ($tool) {
            'get_admin_profile' => GetAdminProfile::class,
            'get_global_settings' => GetGlobalSettings::class,
            'list_domains' => ListDomains::class,
            'list_mailboxes' => ListMailboxes::class,
            'refresh_mailcow_inventory' => RefreshMailcowInventory::class,
            'set_domain_access' => SetDomainAccess::class,
            'set_mailbox_access' => SetMailboxAccess::class,
            'set_mailbox_smtp_access' => SetMailboxSmtpAccess::class,
            'update_global_settings' => UpdateGlobalSettings::class,
            default => abort(404),
        };

        $response = app($toolClass)->handleForAdmin(new ToolRequest($request->json()->all()), $request->user());
        $result = $response instanceof ResponseFactory ? $response : new ResponseFactory($response);

        return response()->json([
            'isError' => $result->responses()->contains(fn (ToolResponse $response): bool => $response->isError()),
            'content' => $result->responses()->map(fn (ToolResponse $response): array => $response->content()->toArray())->all(),
            'structuredContent' => $result->getStructuredContent(),
        ])->header('Cache-Control', 'no-store, private');
    }
}
