import { useEffect, useRef, useState } from 'react';
import { LoaderCircle } from 'lucide-react';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { connectEmailReview, type CallTool, type EmailReview, type EmailSubmission } from './connection';

export function EmailConfirmation() {
    const [call, setCall] = useState<CallTool>();
    const [review, setReview] = useState<EmailReview | null>();
    const [connectionFailed, setConnectionFailed] = useState(false);

    useEffect(() => {
        let current = true;
        void connectEmailReview(
            (connected) => { if (current) setCall(() => connected); },
            (incoming) => { if (current) setReview(incoming); },
        ).catch(() => { if (current) setConnectionFailed(true); });

        return () => { current = false; };
    }, []);

    if (connectionFailed || review === null) {
        return <div className="p-4"><Alert variant="destructive"><AlertDescription>
            ChatGPT could not load the confirmation controls. Prepare a new preview in this chat.
        </AlertDescription></Alert></div>;
    }

    return review && call
        ? <EmailReviewForm key={review.preview.action_reference} call={call} review={review} />
        : <p role="status" className="p-4 text-sm text-muted-foreground">Waiting for the email preview…</p>;
}

function EmailReviewForm({ call, review }: { call: CallTool; review: EmailReview }) {
    const { preview } = review;
    const [pending, setPending] = useState(false);
    const [canceled, setCanceled] = useState(false);
    const [result, setResult] = useState<EmailSubmission>();
    const [error, setError] = useState('');
    const submitted = useRef(false);

    async function send() {
        if (submitted.current || canceled) return;
        if (Date.now() >= Date.parse(preview.expires_at)) {
            setError('This preview expired. Prepare and review a new email.');
            return;
        }

        submitted.current = true;
        setPending(true);
        try {
            setResult(await call('send_prepared_email', { action_reference: preview.action_reference, confirmation: review.confirmation }));
        } catch (failure) {
            const message = failure instanceof Error ? failure.message : 'Submission could not be verified.';
            setError(message + ' Reference ' + preview.action_reference + '. If submission was interrupted, verify delivery before preparing another email.');
        } finally {
            setPending(false);
        }
    }

    return (
        <main className="mx-auto grid max-w-2xl gap-4 p-4 sm:p-6">
            <h1 className="text-xl font-semibold">Review email</h1>
            <dl className="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-2 rounded-lg border bg-card p-4 text-sm">
                <dt className="font-medium">From</dt><dd className="wrap-anywhere">{preview.from}</dd>
                <dt className="font-medium">To</dt>
                <dd className="grid gap-1">{preview.to.map((recipient) => <span key={recipient} className="wrap-anywhere">{recipient}</span>)}</dd>
                <dt className="font-medium">Subject</dt><dd className="whitespace-pre-wrap wrap-anywhere">{preview.subject}</dd>
            </dl>
            <section aria-label="Message body" className="rounded-lg border bg-card p-4">
                <pre className="font-sans text-sm leading-relaxed whitespace-pre-wrap wrap-anywhere">{preview.body}</pre>
            </section>
            {error && <Alert variant="destructive" role="alert"><AlertDescription>{error}</AlertDescription></Alert>}
            {result && <Alert role="status" variant={result.status === 'sent' ? 'default' : 'destructive'}>
                <AlertDescription>{result.message} Reference {result.correlation_id}.</AlertDescription>
            </Alert>}
            {canceled && <p role="status" className="text-sm text-muted-foreground">Email canceled.</p>}
            {!result && !canceled && !error && (
                <>
                    <p className="text-xs text-muted-foreground">Confirm by <time dateTime={preview.expires_at}>{new Date(preview.expires_at).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}</time>.</p>
                    <div className="flex flex-wrap justify-end gap-2">
                        <Button variant="outline" disabled={pending} onClick={() => setCanceled(true)}>Cancel</Button>
                        <Button disabled={pending} aria-busy={pending} onClick={send}>
                            {pending && <LoaderCircle className="motion-safe:animate-spin" aria-hidden="true" />}
                            {pending ? 'Submitting email…' : 'Confirm and send'}
                        </Button>
                    </div>
                </>
            )}
        </main>
    );
}
