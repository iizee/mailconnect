<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Administrator sign-in | Zaksys Mail Connect</title>
    @vite(['resources/css/app.css', 'resources/js/auth-submit.ts'])
</head>
<body class="bg-muted text-foreground">
    <main class="grid min-h-dvh place-items-center px-4 py-10">
        <section aria-labelledby="login-heading" class="grid w-full max-w-sm gap-6 rounded-xl border bg-card p-6 text-card-foreground shadow-sm sm:p-8">
            <header class="grid gap-2">
                <p class="text-sm font-medium text-muted-foreground">Zaksys Mail Connect</p>
                <h1 id="login-heading" class="text-2xl font-semibold tracking-tight">Administrator sign-in</h1>
            </header>

            <form method="post" action="{{ route('login.store') }}" class="grid gap-4" data-pending-submit>
                @csrf
                <div class="grid gap-2">
                    <label for="email" class="text-sm font-medium">Email address</label>
                    <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="username" required maxlength="254"
                        @error('email') aria-invalid="true" aria-describedby="email-error" @enderror
                        class="w-full rounded-md border border-input bg-background px-3 py-2.5 focus-visible:outline-2 focus-visible:outline-offset-2">
                    @error('email')
                        <p id="email-error" role="alert" class="text-sm text-destructive">{{ $message }}</p>
                    @enderror
                </div>
                <div class="grid gap-2">
                    <label for="password" class="text-sm font-medium">Password</label>
                    <input id="password" name="password" type="password" autocomplete="current-password" required maxlength="255"
                        @error('password') aria-invalid="true" aria-describedby="password-error" @enderror
                        class="w-full rounded-md border border-input bg-background px-3 py-2.5 focus-visible:outline-2 focus-visible:outline-offset-2">
                    @error('password')
                        <p id="password-error" role="alert" class="text-sm text-destructive">{{ $message }}</p>
                    @enderror
                </div>
                <x-auth-submit-button pending-label="Signing in…" class="bg-primary text-primary-foreground enabled:hover:bg-primary/90 focus-visible:outline-foreground">
                    Sign in
                </x-auth-submit-button>
            </form>
        </section>
    </main>
</body>
</html>
