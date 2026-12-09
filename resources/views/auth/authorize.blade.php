<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>Authorize ChatGPT | Zaksys Mail Connect</title>
    @vite(['resources/css/app.css', 'resources/js/auth-submit.ts'])
</head>
<body class="bg-muted text-foreground">
    <main class="grid min-h-dvh place-items-center px-4 py-10">
        <section aria-labelledby="consent-heading" class="grid w-full max-w-sm gap-6 rounded-xl border bg-card p-6 text-card-foreground shadow-sm sm:p-8">
            <header class="grid gap-2">
                <p class="text-sm font-medium text-muted-foreground">Zaksys Mail Connect</p>
                <h1 id="consent-heading" class="text-2xl font-semibold tracking-tight">Allow {{ $client->name }} to connect?</h1>
                <p class="text-sm text-muted-foreground">Signed in as {{ $user->name }}.</p>
            </header>
            <p class="text-sm">This connection can show your display name and verify access inside ChatGPT.</p>
            <div class="flex flex-wrap gap-3">
                <form method="post" action="{{ route('passport.authorizations.approve') }}" data-pending-submit>
                    @csrf
                    <input type="hidden" name="auth_token" value="{{ $authToken }}">
                    <x-auth-submit-button pending-label="Allowing…" class="bg-primary text-primary-foreground enabled:hover:bg-primary/90 focus-visible:outline-foreground">
                        Allow access
                    </x-auth-submit-button>
                </form>
                <form method="post" action="{{ route('passport.authorizations.deny') }}" data-pending-submit>
                    @csrf
                    @method('DELETE')
                    <input type="hidden" name="auth_token" value="{{ $authToken }}">
                    <x-auth-submit-button pending-label="Denying…" class="border bg-background enabled:hover:bg-accent focus-visible:outline-foreground">
                        Deny
                    </x-auth-submit-button>
                </form>
            </div>
        </section>
    </main>
</body>
</html>
