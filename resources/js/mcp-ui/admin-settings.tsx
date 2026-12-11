import { useEffect, useRef, useState, type FormEvent } from 'react';
import { Inbox, LoaderCircle, RefreshCw, Search, Settings2, ShieldCheck } from 'lucide-react';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import logo from '../../../public/zaksys-mail-connect.svg?raw';
import { ToolError, type CallTool, type Domain, type Inventory, type Mailbox } from './connection';

const logoUrl = 'data:image/svg+xml,' + encodeURIComponent(logo);
const releaseLabel = 'Phase 2.2.1';
const limit = 100;
const domainBatchLimit = 2;
const refreshStatus = 'Refreshing Mailcow inventory…';
const syncTimeFormat = new Intl.DateTimeFormat(undefined, {
    year: 'numeric',
    month: 'numeric',
    day: 'numeric',
    hour: 'numeric',
    minute: '2-digit',
    second: '2-digit',
    hour12: true,
});

type InventoryView = { domains: Domain[]; mailboxes: Mailbox[]; status: Inventory; notice: string };
type Feedback = { message: string; error?: boolean };
type MailboxChange = { mailbox: Mailbox; enabled: boolean; retryRevocation?: boolean; smtp?: boolean };
type AccessChange = { domain: Domain; enabled: boolean } | MailboxChange;

const credentialLabels: Record<Mailbox['credential_status'], string> = {
    none: 'No credential',
    pending_authorization: 'Awaiting authorization',
    provisioning: 'Provisioning incomplete',
    connected: 'Credential verified',
    blocked: 'Credential blocked',
    revocation_pending: 'Revocation pending',
};

const available = (record: Domain | Mailbox) => record.present_on_server && record.source_active;
const sourceLabel = (record: Domain | Mailbox) => !record.present_on_server ? 'Removed' : record.source_active ? 'Available' : 'Inactive';

async function readInventory(call: CallTool): Promise<InventoryView> {
    const domains = new Map<number, Domain>();
    const mailboxes = new Map<number, Mailbox>();
    async function readDomains() {
        let page: number | null = 1;
        const first = await call('list_domains', { page, limit });
        for (const domain of first.domains) domains.set(domain.id, domain);
        page = first.next_page;
        while (page !== null) {
            const result = await call('list_domains', { page, limit });
            for (const domain of result.domains) domains.set(domain.id, domain);
            page = result.next_page;
        }
        return first;
    }

    async function readMailboxes() {
        let page: number | null = 1;
        while (page !== null) {
            const result: { mailboxes: Mailbox[]; next_page: number | null } = await call('list_mailboxes', { page, limit });
            for (const mailbox of result.mailboxes) mailboxes.set(mailbox.id, mailbox);
            page = result.next_page;
        }
    }

    const [first] = await Promise.all([readDomains(), readMailboxes()]);
    return {
        domains: Array.from(domains.values()).sort((a, b) => a.name.localeCompare(b.name)),
        mailboxes: Array.from(mailboxes.values()).sort((a, b) => a.email.localeCompare(b.email)),
        status: first.inventory,
        notice: first.domain_access_notice,
    };
}

function FeedbackMessage({ feedback }: { feedback: Feedback | null }) {
    return feedback?.error ? (
        <Alert variant="destructive" role="alert"><AlertDescription>{feedback.message}</AlertDescription></Alert>
    ) : (
        <p role="status" className="text-sm text-muted-foreground empty:hidden">{feedback?.message}</p>
    );
}

export function AdminSettings({ call, openingName, connectionFailed }: {
    call?: CallTool;
    openingName?: string;
    connectionFailed?: boolean;
}) {
    const [profileName, setProfileName] = useState<string>();
    const [inventory, setInventory] = useState<InventoryView>();
    const [email, setEmail] = useState('');
    const [savedEmail, setSavedEmail] = useState('');
    const [domainFilter, setDomainFilter] = useState('all');
    const [search, setSearch] = useState('');
    const [reload, setReload] = useState(0);
    const [initialError, setInitialError] = useState<string>();
    const [busy, setBusy] = useState('');
    const [feedback, setFeedback] = useState<Feedback | null>(null);
    const [emailFeedback, setEmailFeedback] = useState<Feedback | null>(null);
    const [change, setChange] = useState<AccessChange>();
    const [aclConfirmed, setAclConfirmed] = useState(false);
    const [reconnect, setReconnect] = useState<number[]>([]);
    const accessControl = useRef<HTMLElement | null>(null);
    const mailboxAccessHeading = useRef<HTMLHeadingElement>(null);
    const generalSettingsHeading = useRef<HTMLHeadingElement>(null);
    const working = useRef(false);

    useEffect(() => {
        if (!call) return;
        let current = true;
        void Promise.all([readInventory(call), call('get_global_settings', {}), call('get_admin_profile', {})])
            .then(([snapshot, settings, profile]) => {
                if (!current) return;
                setInventory(snapshot);
                setEmail(settings.notification_email ?? '');
                setSavedEmail(settings.notification_email ?? '');
                setProfileName(profile.displayName);
            })
            .catch((error: ToolError) => {
                if (current) setInitialError(error.message);
            });
        return () => { current = false; };
    }, [call, reload]);

    const name = profileName ?? openingName;
    const searchTerm = search.trim().toLowerCase();
    const byDomain = new Map<number, Mailbox[]>();
    for (const mailbox of inventory?.mailboxes ?? []) {
        const group = byDomain.get(mailbox.domain_id);
        if (group) group.push(mailbox);
        else byDomain.set(mailbox.domain_id, [mailbox]);
    }
    const selectedDomain = inventory?.domains.some((domain) => String(domain.id) === domainFilter) ? domainFilter : 'all';
    const groups = inventory?.domains
        .filter((domain) => selectedDomain === 'all' || String(domain.id) === selectedDomain)
        .map((domain) => ({
            domain,
            mailboxes: (byDomain.get(domain.id) ?? []).filter((mailbox) => mailbox.email.toLowerCase().includes(searchTerm)),
        }))
        .filter((group) => !searchTerm || group.mailboxes.length > 0);
    const canEnable = inventory?.status.status === 'fresh';

    async function run(label: string, task: (tool: CallTool) => Promise<void>, show: typeof setFeedback = setFeedback) {
        if (!call || working.current) return;
        working.current = true;
        setBusy(label);
        show(null);
        try {
            await task(call);
        } catch (error) {
            show({ message: error instanceof Error ? error.message : 'The request failed. Reload settings before retrying.', error: true });
        } finally {
            working.current = false;
            setBusy('');
        }
    }

    async function recheck(tool: CallTool, success: string) {
        try {
            setInventory(await readInventory(tool));
            setFeedback({ message: success });
        } catch {
            setFeedback({ message: success + ' Reload settings to see the current inventory.', error: true });
        }
    }

    function refresh() {
        void run(refreshStatus, async (tool) => {
            try {
                const result = await tool('refresh_mailcow_inventory', {});
                setInventory((current) => current && { ...current, status: result.inventory });
                await recheck(tool, 'Mailcow inventory refreshed.');
            } catch (error) {
                if (error instanceof ToolError && error.inventory) {
                    const status = error.inventory;
                    setInventory((current) => current && {
                        ...current,
                        status,
                        mailboxes: current.mailboxes.map((mailbox) => ({ ...mailbox, effective_access: false, smtp_access: false })),
                    });
                }
                throw error;
            }
        });
    }

    function reloadSavedSettings() {
        void run('Loading saved settings…', async (tool) => {
            const [snapshot, settings] = await Promise.all([readInventory(tool), tool('get_global_settings', {})]);
            const persistedEmail = settings.notification_email ?? '';
            setInventory(snapshot);
            setSavedEmail(persistedEmail);
            setEmail(persistedEmail);
            setEmailFeedback(null);
            setFeedback({ message: 'Saved settings reloaded.' });
        });
    }

    function confirmChange(request: AccessChange) {
        if (working.current) return;
        accessControl.current = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        setAclConfirmed(false);
        setReconnect([]);
        setChange(request);
    }

    function saveDomain(domain: Domain, enabled: boolean) {
        const selected = reconnectOptions.filter(({ id }) => reconnect.includes(id));
        return run(enabled ? 'Enabling domain…' : 'Revoking domain credentials…', async (tool) => {
            const result = await tool('set_domain_access', {
                id: domain.id, enabled, revision: domain.revision, acl_confirmed: aclConfirmed,
                reconnect: selected.map(({ id, revision }) => ({ id, revision })),
            });
            const updated = new Map(result.mailboxes.map((mailbox) => [mailbox.id, mailbox]));
            setInventory((current) => current && {
                ...current,
                domains: current.domains.map((item) => item.id === domain.id ? result.domain : item),
                mailboxes: current.mailboxes.map((item) => updated.get(item.id) ??
                    (item.domain_id === domain.id && !result.domain.ai_enabled ? { ...item, effective_access: false, smtp_access: false } : item)),
            });
            const pending = result.domain.pending_revocations;
            const connected = result.mailboxes.filter((mailbox) => mailbox.effective_access).length;
            const message = enabled
                ? 'Domain access enabled. ' + (selected.length ? connected + ' of ' + selected.length + ' selected mailboxes connected.' : 'Individual approvals are ready for review.')
                : 'Domain access disabled. ' + (pending ? 'Revocation is still pending for ' + pending + (pending === 1 ? ' mailbox.' : ' mailboxes.') : 'Connector credentials cleared.');
            await recheck(tool, message);
        });
    }

    function saveMailbox({ mailbox, enabled, retryRevocation, smtp }: MailboxChange) {
        const label = smtp
            ? enabled ? 'Verifying SMTP access…' : 'Revoking SMTP access…'
            : enabled ? 'Verifying mailbox access…' : 'Revoking mailbox access…';
        const args = { id: mailbox.id, enabled, revision: mailbox.revision, acl_confirmed: aclConfirmed };
        return run(label, async (tool) => {
            const result = smtp
                ? await tool('set_mailbox_smtp_access', args)
                : await tool('set_mailbox_access', { ...args, retry_revocation: retryRevocation });
            setInventory((current) => current && {
                ...current,
                mailboxes: current.mailboxes.map((item) => item.id === mailbox.id ? result.mailbox : item),
            });
            const saved = result.mailbox;
            if (smtp) {
                const message = enabled
                    ? saved.smtp_access ? 'Mailbox authorized for SMTP sending.' : 'SMTP sending remains blocked.'
                    : saved.smtp_credential_status === 'revocation_pending' ? 'SMTP sending is blocked. Credential revocation is pending.' : 'SMTP credential cleared.';
                await recheck(tool, message);
                return;
            }
            const message = enabled
                ? saved.effective_access ? 'Mailbox connected for IMAP.' : 'Mailbox access remains blocked.'
                : saved.credential_status === 'revocation_pending' ? 'Access is blocked. Credential revocation is pending.' : 'Connector credential cleared.';
            await recheck(tool, message);
        });
    }

    async function saveAccess() {
        if (!change || !call || working.current) return;
        if ('domain' in change) await saveDomain(change.domain, change.enabled);
        else await saveMailbox(change);
        setChange(undefined);
    }

    function saveEmail(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        void run('Saving notification email…', async (tool) => {
            const settings = await tool('update_global_settings', { notification_email: email.trim() || null });
            setEmail(settings.notification_email ?? '');
            setSavedEmail(settings.notification_email ?? '');
            setEmailFeedback({ message: settings.notification_email ? 'Notification email saved.' : 'Notification email cleared.' });
        }, setEmailFeedback);
    }

    function goToGeneralSettings() {
        const heading = generalSettingsHeading.current;
        if (!heading) return;

        const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        heading.focus({ preventScroll: true });
        heading.scrollIntoView({ behavior: reducedMotion ? 'instant' : 'smooth', block: 'start' });
    }

    const changingDomain = change && 'domain' in change ? change.domain : undefined;
    const changingMailbox = change && 'mailbox' in change ? change.mailbox : undefined;
    const changingSmtp = change && 'mailbox' in change && change.smtp;
    const reconnectOptions = changingDomain && change?.enabled
        ? (groups?.find(({ domain }) => domain.id === changingDomain.id)?.mailboxes ?? []).filter((mailbox) =>
            mailbox.ai_enabled && available(mailbox) && mailbox.credential_status !== 'revocation_pending')
        : [];
    const needsAcl = !!change?.enabled && (!!changingMailbox || reconnect.length > 0);
    const status = inventory?.status;
    const refreshing = busy === refreshStatus;
    const lastSynced = status?.last_synced_at;
    const lastSyncedLabel = lastSynced && syncTimeFormat.formatToParts(new Date(lastSynced))
        .map(({ type, value }) => type === 'dayPeriod' ? value.toUpperCase() : value)
        .join('');
    const statusText = status?.status === 'fresh' ? 'Last refresh succeeded' : status?.status === 'stale' ? 'Inventory stale' : 'Awaiting first sync';

    return (
        <main className="mx-auto grid max-w-4xl gap-4 p-3 sm:gap-5 sm:p-5">
            <header className="grid gap-4 rounded-xl bg-linear-to-br from-brand-dark to-brand-teal px-4 py-5 text-white sm:px-6">
                <div className="flex min-w-0 items-center gap-3">
                    <img src={logoUrl} alt="" className="size-10 shrink-0 rounded-lg bg-white p-1.5" />
                    <div className="min-w-0">
                        <div className="flex flex-wrap items-baseline gap-x-2 gap-y-1">
                            <p className="text-sm font-medium text-brand-accent">Zaksys Mail Connect</p>
                            <span className="text-xs text-white/80">{releaseLabel}</span>
                        </div>
                        <h1 className="text-xl font-semibold tracking-tight sm:text-2xl">Administration settings</h1>
                    </div>
                </div>
                {name && <p className="text-sm wrap-anywhere">Signed in as {name}</p>}
                {status && (
                    <div className="flex flex-wrap items-end justify-between gap-3 border-t border-white/20 pt-4">
                        <div className="grid gap-1 text-sm">
                            <p className="font-medium">Mailcow <span className="text-brand-accent">· {statusText}</span></p>
                            <p className="text-white/80">{lastSynced ? <>Last successful sync <time dateTime={lastSynced}>{lastSyncedLabel}</time></> : 'No successful sync recorded.'}</p>
                        </div>
                        <div className="flex flex-wrap gap-2">
                            <Button type="button" variant="outline" onClick={goToGeneralSettings} className="border-white/40 bg-transparent text-white hover:bg-white/15 hover:text-white">
                                <Settings2 aria-hidden="true" /> General settings
                            </Button>
                            <Button type="button" disabled={!!busy} aria-busy={refreshing} onClick={refresh} className="bg-brand-mint text-brand-dark hover:bg-brand-accent">
                                <RefreshCw aria-hidden="true" className={refreshing ? 'motion-safe:animate-spin' : undefined} />
                                {refreshing ? 'Refreshing…' : 'Refresh'}
                            </Button>
                        </div>
                    </div>
                )}
            </header>

            {!inventory && (
                connectionFailed || initialError ? (
                    <div className="grid justify-items-start gap-3">
                        <FeedbackMessage feedback={{ error: true, message: initialError ?? 'Could not connect to ChatGPT. Reopen administration settings to try again.' }} />
                        {call && <Button variant="outline" onClick={() => { setInitialError(undefined); setReload(reload + 1); }}>Retry loading</Button>}
                    </div>
                ) : (
                    <div role="status" className="grid gap-3">
                        <p className="text-sm text-muted-foreground">{call ? 'Loading administration settings…' : 'Connecting to ChatGPT…'}</p>
                        <Skeleton className="h-28" />
                    </div>
                )
            )}

            {inventory && (
                <>
                    {status?.error && <Alert variant="destructive"><AlertDescription>{status.error} Showing the saved inventory. New approvals require a successful refresh.</AlertDescription></Alert>}
                    <p role="status" className="text-sm text-muted-foreground empty:hidden">{change ? '' : busy}</p>
                    <FeedbackMessage feedback={feedback} />
                    {(feedback?.error || emailFeedback?.error) && (
                        <Button variant="outline" className="w-fit" aria-disabled={!!busy} onClick={reloadSavedSettings}>Reload saved settings</Button>
                    )}

                    <dl className="grid grid-cols-3 gap-2 sm:gap-3">
                        {[
                            ['Domains', inventory.domains.filter((domain) => domain.present_on_server).length],
                            ['Mailboxes', inventory.mailboxes.filter((mailbox) => mailbox.present_on_server).length],
                            ['Connected mailboxes', inventory.mailboxes.filter((mailbox) => mailbox.effective_access).length],
                        ].map(([label, count]) => (
                            <div key={label} className="flex flex-col gap-1 rounded-lg border bg-card px-2.5 py-3 sm:px-4">
                                <dt className="text-xs text-muted-foreground sm:text-sm">{label}</dt>
                                <dd className="text-xl font-semibold tabular-nums">{count}</dd>
                            </div>
                        ))}
                    </dl>

                    <Card>
                        <CardHeader>
                            <CardTitle><h2 ref={mailboxAccessHeading} tabIndex={-1} className="flex items-center gap-2 text-base"><Inbox className="size-4" aria-hidden="true" /> Mailbox access</h2></CardTitle>
                            <CardDescription>{inventory.notice}</CardDescription>
                        </CardHeader>
                        <CardContent className="grid gap-4">
                            <div className="grid gap-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,1.4fr)_auto] sm:items-end">
                                <div className="grid gap-1.5">
                                    <Label htmlFor="domain-filter">Domain</Label>
                                    <Select value={selectedDomain} onValueChange={setDomainFilter}>
                                        <SelectTrigger id="domain-filter" className="w-full"><SelectValue /></SelectTrigger>
                                        <SelectContent position="popper">
                                            <SelectItem value="all">All domains</SelectItem>
                                            {inventory.domains.map((domain) => <SelectItem key={domain.id} value={String(domain.id)}>{domain.name}</SelectItem>)}
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="email-search">Search email addresses</Label>
                                    <div className="relative">
                                        <Search className="pointer-events-none absolute inset-y-0 left-2.5 my-auto size-4 text-muted-foreground" aria-hidden="true" />
                                        <Input id="email-search" placeholder="Search by email" maxLength={254} value={search} onChange={(event) => setSearch(event.target.value)} className="pl-8" />
                                    </div>
                                </div>
                                {(search || selectedDomain !== 'all') && <Button variant="outline" onClick={() => { setSearch(''); setDomainFilter('all'); document.getElementById('email-search')?.focus(); }}>Clear filters</Button>}
                            </div>

                            {groups?.length === 0 && <p className="rounded-lg border border-dashed p-4 text-sm text-muted-foreground">{inventory.domains.length ? 'No mailboxes match these filters.' : 'No domains in the saved inventory. Refresh to discover Mailcow domains.'}</p>}
                            {groups?.map(({ domain, mailboxes }) => (
                                <section key={domain.id} aria-labelledby={'domain-' + domain.id} className="min-w-0 overflow-hidden rounded-lg border">
                                    <div className="flex flex-wrap items-center justify-between gap-3 bg-muted/60 px-3 py-3 sm:px-4">
                                        <div className="min-w-0">
                                            <h3 id={'domain-' + domain.id} className="font-semibold wrap-anywhere">{domain.name}</h3>
                                            <p className="text-xs text-muted-foreground">{sourceLabel(domain)} · {mailboxes.length} {mailboxes.length === 1 ? 'mailbox' : 'mailboxes'}</p>
                                            {domain.pending_revocations > 0 && (
                                                <p className="text-xs text-muted-foreground">{domain.pending_revocations} {domain.pending_revocations === 1 ? 'mailbox has' : 'mailboxes have'} pending revocation</p>
                                            )}
                                        </div>
                                        <div className="flex flex-wrap items-center gap-3">
                                            {!domain.ai_enabled && domain.pending_revocations > 0 && (
                                                <Button variant="outline" size="sm" disabled={!!busy} onClick={() => confirmChange({ domain, enabled: false })}>
                                                    Retry domain revocation
                                                </Button>
                                            )}
                                            <Label className="gap-2 whitespace-nowrap font-normal">
                                                Domain approval
                                                <Switch
                                                    aria-label={'Approve domain ' + domain.name}
                                                    checked={domain.ai_enabled}
                                                    disabled={!!busy || (!domain.ai_enabled && (!available(domain) || !canEnable))}
                                                    onCheckedChange={(enabled) => confirmChange({ domain, enabled })}
                                                />
                                            </Label>
                                        </div>
                                    </div>
                                    {mailboxes.length === 0 ? <p className="border-t px-3 py-3 text-sm text-muted-foreground">No mailboxes in this domain.</p> : (
                                        <ul className="divide-y border-t">
                                            {mailboxes.map((mailbox) => (
                                                <li key={mailbox.id} className="flex flex-wrap items-center justify-between gap-3 px-3 py-3 sm:px-4">
                                                    <div className="min-w-0">
                                                        <p className="text-sm font-medium wrap-anywhere">{mailbox.email}</p>
                                                        <div className="mt-1 flex flex-wrap items-center gap-1.5 text-xs text-muted-foreground">
                                                            <span>{sourceLabel(mailbox)}</span>
                                                            <span>{mailbox.ai_enabled ? 'Approved' : 'No individual approval'}</span>
                                                            <Badge variant="outline" className={mailbox.effective_access ? 'border-brand-mint bg-brand-accent/20 text-foreground' : ''}>
                                                                {mailbox.effective_access ? 'Access enabled' : 'Access off'}
                                                            </Badge>
                                                            <span>{credentialLabels[mailbox.credential_status]}</span>
                                                            {mailbox.allowed_protocols.length > 0 && <span>{mailbox.allowed_protocols.map((protocol) => protocol.toUpperCase()).join(', ')}</span>}
                                                            {(mailbox.effective_access || mailbox.smtp_credential_status !== 'none') && (
                                                                <Badge variant="outline">
                                                                    {mailbox.smtp_access ? 'SMTP authorized' : 'SMTP ' + credentialLabels[mailbox.smtp_credential_status].toLowerCase()}
                                                                </Badge>
                                                            )}
                                                        </div>
                                                        {mailbox.credential_error && <p className="mt-1 text-xs text-destructive wrap-anywhere">{mailbox.credential_error}</p>}
                                                        {mailbox.smtp_credential_error && <p className="mt-1 text-xs text-destructive wrap-anywhere">{mailbox.smtp_credential_error}</p>}
                                                    </div>
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        {mailbox.credential_status === 'revocation_pending' && (
                                                            <Button size="sm" variant="outline" disabled={!!busy} onClick={() => confirmChange({ mailbox, enabled: false, retryRevocation: true })}>
                                                                Retry revocation
                                                            </Button>
                                                        )}
                                                        {mailbox.ai_enabled && (
                                                            <Button size="sm" variant="outline" disabled={!!busy} onClick={() => confirmChange({ mailbox, enabled: false })}>Disable</Button>
                                                        )}
                                                        {!mailbox.effective_access && mailbox.credential_status !== 'revocation_pending' && (
                                                            <Button size="sm" disabled={!!busy || !canEnable || !available(mailbox) || !available(domain) || !domain.ai_enabled}
                                                                onClick={() => confirmChange({ mailbox, enabled: true })}>
                                                                {mailbox.credential_status === 'blocked' || mailbox.credential_status === 'provisioning' ? 'Retry authorization' : 'Authorize mailbox'}
                                                            </Button>
                                                        )}
                                                        {mailbox.effective_access && !mailbox.smtp_access && mailbox.smtp_credential_status !== 'revocation_pending' && (
                                                            <Button size="sm" variant="outline" disabled={!!busy || !canEnable} onClick={() => confirmChange({ mailbox, enabled: true, smtp: true })}>
                                                                {mailbox.smtp_credential_status === 'none' ? 'Authorize SMTP' : 'Retry SMTP authorization'}
                                                            </Button>
                                                        )}
                                                        {mailbox.smtp_credential_status !== 'none' && (
                                                            <Button size="sm" variant="outline" disabled={!!busy} onClick={() => confirmChange({ mailbox, enabled: false, smtp: true })}>
                                                                {mailbox.smtp_credential_status === 'revocation_pending' ? 'Retry SMTP revocation' : 'Disable SMTP'}
                                                            </Button>
                                                        )}
                                                    </div>
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                </section>
                            ))}
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle>
                                <h2 ref={generalSettingsHeading} tabIndex={-1} className="flex scroll-mt-4 items-center gap-2 rounded-sm text-base focus-visible:outline-2 focus-visible:outline-offset-2">
                                    <Settings2 className="size-4" aria-hidden="true" /> General settings
                                </h2>
                            </CardTitle>
                            <CardDescription id="notification-help">This address applies to all mailboxes. It is stored for future notifications. Leave it blank to clear the setting.</CardDescription>
                        </CardHeader>
                        <CardContent>
                            <form className="grid gap-3" onSubmit={saveEmail}>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="notification-email">Notification email</Label>
                                    <Input id="notification-email" type="email" aria-describedby="notification-help" maxLength={254} autoComplete="off" placeholder="alerts@example.com" value={email} readOnly={!!busy} onChange={(event) => { setEmail(event.target.value); setEmailFeedback(null); }} />
                                </div>
                                <Button type="submit" aria-disabled={!!busy} disabled={email.trim() === savedEmail} className="w-fit">Save notification email</Button>
                                <FeedbackMessage feedback={emailFeedback} />
                            </form>
                        </CardContent>
                    </Card>
                </>
            )}

            <Dialog open={!!change} onOpenChange={(open) => { if (!open && !working.current) setChange(undefined); }}>
                {change && (
                    <DialogContent showCloseButton={!busy} onCloseAutoFocus={(event) => {
                        event.preventDefault();
                        const trigger = accessControl.current;
                        if (trigger?.isConnected) trigger.focus();
                        else mailboxAccessHeading.current?.focus();
                    }}>
                        <DialogHeader>
                            <ShieldCheck className="size-5 text-muted-foreground" aria-hidden="true" />
                            <DialogTitle className="wrap-anywhere">
                                {changingSmtp
                                    ? change.enabled ? 'Authorize SMTP for ' : 'Revoke SMTP for '
                                    : change.enabled ? (changingDomain ? 'Enable ' : 'Authorize ') : 'mailbox' in change && change.retryRevocation ? 'Retry revocation for ' : 'Disable '}
                                {changingDomain?.name ?? changingMailbox?.email}?
                            </DialogTitle>
                            <DialogDescription>
                                {changingSmtp
                                    ? change.enabled
                                        ? 'Create and verify a separate SMTP-only app password for sending from this mailbox.'
                                        : 'Stop SMTP sending for this mailbox and revoke its SMTP app password.'
                                    : change.enabled
                                    ? changingDomain
                                        ? 'Select up to ' + domainBatchLimit + ' displayed, previously approved mailboxes to reconnect now. Remaining mailboxes can be authorized individually.'
                                        : 'Create or verify an IMAP-only app password for this mailbox.'
                                    : changingDomain
                                        ? 'Block access to every mailbox in this domain immediately, keep individual approvals, and revoke connector credentials in batches.'
                                        : 'Block access immediately and revoke the connector app password for this mailbox.'}
                            </DialogDescription>
                        </DialogHeader>
                        {reconnectOptions.length > 0 && (
                            <fieldset disabled={!!busy} className="grid max-h-45 gap-2 overflow-y-auto p-1">
                                <legend className="mb-2 text-sm font-medium">Mailboxes to reconnect</legend>
                                {reconnectOptions.map(({ id, email }) => (
                                    <Label key={id} className="items-start gap-2 font-normal wrap-anywhere">
                                        <Checkbox
                                            checked={reconnect.includes(id)}
                                            disabled={reconnect.length >= domainBatchLimit && !reconnect.includes(id)}
                                            onCheckedChange={(checked) => {
                                                setAclConfirmed(false);
                                                setReconnect((current) => checked === true ? [...current, id] : current.filter((selected) => selected !== id));
                                            }}
                                        />
                                        {email}
                                    </Label>
                                ))}
                            </fieldset>
                        )}
                        {needsAcl && (
                            <Label className="items-start gap-2 font-normal">
                                <Checkbox disabled={!!busy} checked={aclConfirmed} onCheckedChange={(checked) => setAclConfirmed(checked === true)} />
                                I checked that Mailcow allows App Passwords for {changingMailbox ? 'this mailbox' : 'the selected mailboxes'}.
                            </Label>
                        )}
                        <span role="status" className="sr-only">{busy}</span>
                        <DialogFooter>
                            <DialogClose asChild><Button variant="outline" disabled={!!busy}>Cancel</Button></DialogClose>
                            <Button type="button" aria-busy={!!busy} disabled={!!busy || (needsAcl && !aclConfirmed)} onClick={saveAccess}>
                                {busy && <LoaderCircle aria-hidden="true" className="motion-safe:animate-spin" />}
                                {busy || (changingSmtp ? change.enabled ? 'Authorize SMTP' : 'Revoke SMTP' : change.enabled
                                    ? changingDomain ? 'Enable domain' : 'Authorize mailbox'
                                    : changingDomain?.ai_enabled === false || ('mailbox' in change && change.retryRevocation)
                                        ? 'Retry revocation' : changingDomain ? 'Disable domain' : 'Disable mailbox')}
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                )}
            </Dialog>
        </main>
    );
}

