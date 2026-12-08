import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader } from '@/components/ui/card';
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

if (container) {
    createRoot(container).render(
        <StrictMode>
            <App />
        </StrictMode>,
    );
}
