<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Dashboard | Zaksys Mail Connect</title>
    @vite(['resources/css/app.css', 'resources/js/auth-submit.ts'])
</head>
<body class="bg-muted text-foreground">
    <main class="grid min-h-dvh place-items-center px-4 py-10">
        <section aria-labelledby="dashboard-heading" class="grid w-full max-w-sm gap-6 rounded-xl border bg-card p-6 text-card-foreground shadow-sm sm:p-8">
            <header class="grid gap-2">
                <p class="text-sm font-medium text-muted-foreground">Zaksys Mail Connect</p>
                <h1 id="dashboard-heading" class="text-2xl font-semibold tracking-tight">Dashboard</h1>
                <p class="text-sm text-muted-foreground">You are signed in.</p>
            </header>

            @if (app()->isLocal())
                <a href="{{ route('ui.preview') }}" class="w-fit rounded-sm text-sm font-medium underline underline-offset-4 focus-visible:outline-2 focus-visible:outline-offset-4">Open local UI preview</a>
            @endif

            <form method="post" action="{{ route('logout') }}" data-pending-submit>
                @csrf
                <x-auth-submit-button pending-label="Signing out…" class="w-full border enabled:hover:bg-muted">
                    Sign out
                </x-auth-submit-button>
            </form>
        </section>
    </main>
</body>
</html>
