export type Inventory = {
    status: 'fresh' | 'stale' | 'never_synced';
    last_synced_at: string | null;
    error: string | null;
};

type Source = { id: number; ai_enabled: boolean; source_active: boolean; present_on_server: boolean };
export type Domain = Source & { name: string; revision: number; pending_revocations: number };
export type Mailbox = Source & {
    email: string;
    domain_id: number;
    effective_access: boolean;
    revision: string;
    credential_status: 'none' | 'pending_authorization' | 'provisioning' | 'connected' | 'blocked' | 'revocation_pending';
    allowed_protocols: string[];
    credential_error: string | null;
};

type Page = { next_page: number | null; inventory: Inventory };
type Pagination = { page: number; limit: number };
type Approval = { id: number; enabled: boolean; acl_confirmed?: boolean };
type Settings = { notification_email: string | null };
type Profile = { displayName: string };
type InventorySummary = { inventory: Inventory; domain_count: number; mailbox_count: number };

type Tools = {
    get_admin_profile: [Record<string, never>, Profile];
    get_global_settings: [Record<string, never>, Settings];
    list_domains: [Pagination, Page & { domains: Domain[]; domain_access_notice: string }];
    list_mailboxes: [Pagination, Page & { mailboxes: Mailbox[] }];
    refresh_mailcow_inventory: [Record<string, never>, InventorySummary];
    set_domain_access: [Approval & { revision: number; reconnect?: Pick<Mailbox, 'id' | 'revision'>[] }, { domain: Domain; mailboxes: Mailbox[] }];
    set_mailbox_access: [Approval & { revision: string; retry_revocation?: boolean }, { mailbox: Mailbox }];
    update_global_settings: [Settings, Settings];
};

type ToolName = keyof Tools;
type ToolResult = {
    isError?: boolean;
    content?: { type: string; text?: string }[];
    structuredContent?: unknown;
    _meta?: Record<string, unknown>;
};
type Transport = (name: ToolName, args: Tools[ToolName][0]) => Promise<ToolResult>;
export type CallTool = <Name extends ToolName>(name: Name, args: Tools[Name][0]) => Promise<Tools[Name][1]>;

export class ToolError extends Error {
    constructor(message: string, public readonly inventory?: Inventory) {
        super(message);
    }
}

type McpApp = {
    callServerTool: (params: { name: ToolName; arguments: Tools[ToolName][0] }) => Promise<ToolResult>;
    onToolResult: (receive: (result: ToolResult) => void) => void;
    autoResize: () => void;
};

declare global {
    interface Window {
        createMcpApp: (setup: (app: McpApp) => void) => Promise<void>;
    }
}

const reconnect = 'Reconnect Zaksys Mail Connect in ChatGPT, then open administration settings again.';
const networkFailure = 'The request could not be verified. Check your connection and reload settings before retrying.';

function hostFailure(message: string): string | undefined {
    if (/401|unauthenticated|unauthorized|oauth|token.*expired|active administrator/i.test(message)) {
        return reconnect;
    }
    if (/cancel|denied by user|declined|reject.*user/i.test(message)) {
        return 'The request was canceled. Reload settings to confirm the saved state.';
    }
    if (/403|permission|forbidden|confirm|approval required/i.test(message)) {
        return 'ChatGPT did not authorize this request. Check the connector permissions and confirm the action if prompted.';
    }
}

function bindTool(transport: Transport, embedded = false): CallTool {
    return async <Name extends ToolName>(name: Name, args: Tools[Name][0]): Promise<Tools[Name][1]> => {
        let result: ToolResult;
        try {
            result = await transport(name, args);
        } catch (error) {
            if (error instanceof ToolError) throw error;
            const message = error instanceof Error ? error.message : '';
            throw new ToolError((embedded && hostFailure(message)) || networkFailure);
        }

        if (result.isError) {
            if (embedded && result._meta?.['mcp/www_authenticate']) throw new ToolError(reconnect);
            const message = result.content?.find((item) => item.type === 'text')?.text;
            const inventory = (result.structuredContent as Partial<InventorySummary> | undefined)?.inventory;
            throw new ToolError((embedded && hostFailure(message ?? '')) || message || networkFailure, inventory);
        }
        if (!result.structuredContent || typeof result.structuredContent !== 'object') {
            throw new ToolError(networkFailure);
        }

        return result.structuredContent as Tools[Name][1];
    };
}

export function connectPreview(endpoint: string, csrf: string): CallTool {
    return bindTool(async (name, args) => {
        const response = await fetch(endpoint.replace('_tool_', name), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify(args),
        });

        if (response.status === 401 || response.status === 419) {
            throw new ToolError('Your local session expired. Sign in again to continue.');
        }
        if (response.status === 403) throw new ToolError('An active administrator account is required.');
        if (response.status === 422 && name === 'update_global_settings') {
            throw new ToolError('Enter a valid email address or leave the field blank to clear it.');
        }
        if (!response.ok) throw new ToolError(networkFailure);

        return response.json();
    });
}

export async function connectHost(ready: (call: CallTool) => void, receiveProfile: (name: string) => void): Promise<void> {
    await window.createMcpApp((app) => {
        app.onToolResult((result) => {
            const profile = result.structuredContent as Partial<Profile> | undefined;
            if (!result.isError && typeof profile?.displayName === 'string') receiveProfile(profile.displayName);
        });
        ready(bindTool((name, args) => app.callServerTool({ name, arguments: args }), true));
        app.autoResize();
    });
}

