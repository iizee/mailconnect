import { StrictMode, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';

function App() {
    return (
        <main className="grid min-h-dvh place-items-center bg-muted p-4">
            <Card className="w-full max-w-md">
                <CardHeader>
                    <h1 className="text-xl font-semibold">Zaksys Mail Connect</h1>
                    <p className="text-sm text-muted-foreground">Local UI preview</p>
                </CardHeader>
                <CardContent>
                    <Dialog>
                        <DialogTrigger asChild>
                            <Button variant="outline">About this preview</Button>
                        </DialogTrigger>
                        <DialogContent>
                            <DialogHeader>
                                <DialogTitle>Local UI preview</DialogTitle>
                                <DialogDescription>
                                    This preview checks the interface components using sample UI only.
                                </DialogDescription>
                            </DialogHeader>
                            <DialogFooter>
                                <DialogClose asChild>
                                    <Button type="button">Close preview details</Button>
                                </DialogClose>
                            </DialogFooter>
                        </DialogContent>
                    </Dialog>
                </CardContent>
            </Card>
        </main>
    );
}

const container = document.getElementById('mcp-ui');

type ToolResult = {
    isError?: boolean;
    structuredContent?: { displayName?: unknown };
};

type McpApp = {
    callServerTool: (params: { name: string; arguments: Record<string, never> }) => Promise<ToolResult>;
    onToolResult: (receive: (result: ToolResult) => void) => void;
    autoResize: () => void;
};

declare global {
    interface Window {
        createMcpApp: (setup: (app: McpApp) => void) => Promise<void>;
    }
}

function displayName(result: ToolResult): string | undefined {
    const name = result.structuredContent?.displayName;

    return !result.isError && typeof name === 'string' ? name : undefined;
}

function AdminSettings({ app, name, connectionFailed }: { app?: McpApp; name?: string; connectionFailed?: boolean }) {
    const [checkedName, setCheckedName] = useState<string>();
    const [status, setStatus] = useState('');
    const [checking, setChecking] = useState(false);
    const administratorName = checkedName ?? name;

    async function checkConnection() {
        if (!app) return;

        setChecking(true);
        setStatus('Checking connection…');
        try {
            const result = await app.callServerTool({ name: 'get_admin_profile', arguments: {} });
            const verifiedName = displayName(result);
            if (verifiedName === undefined) {
                throw new Error('Profile unavailable');
            }
            setCheckedName(verifiedName);
            setStatus('Connection verified.');
        } catch {
            setStatus('Could not verify the connection. Reconnect Zaksys Mail Connect if the problem persists.');
        } finally {
            setChecking(false);
        }
    }

    return (
        <main className="p-3">
            <Card className="mx-auto max-w-md">
                <CardHeader>
                    <CardTitle role="heading" aria-level={1}>Zaksys Mail Connect</CardTitle>
                    <CardDescription>
                        {administratorName ? `Signed in as ${administratorName}.` : 'Administrator connection check'}
                    </CardDescription>
                </CardHeader>
                <CardContent className="flex flex-col items-start gap-3">
                    <Button type="button" variant="outline" onClick={checkConnection} disabled={!app || checking}>
                        Check connection
                    </Button>
                    <p role="status" className="text-sm text-muted-foreground">
                        {connectionFailed ? 'Could not connect to ChatGPT.' : app ? status : 'Connecting…'}
                    </p>
                </CardContent>
            </Card>
        </main>
    );
}

if (container?.hasAttribute('data-mcp-app')) {
    const root = createRoot(container);
    root.render(<AdminSettings />);

    void window.createMcpApp((app) => {
        app.onToolResult((result) => root.render(<AdminSettings app={app} name={displayName(result)} />));
        root.render(<AdminSettings app={app} />);
        app.autoResize();
    }).catch(() => root.render(<AdminSettings connectionFailed />));
} else if (container) {
    createRoot(container).render(
        <StrictMode>
            <App />
        </StrictMode>,
    );
}
