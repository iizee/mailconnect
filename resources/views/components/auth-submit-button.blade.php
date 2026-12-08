@props(['pendingLabel'])

<button type="submit" data-submit-button {{ $attributes->class([
    'inline-flex items-center justify-center rounded-md px-4 py-2.5 text-sm font-medium',
    'focus-visible:outline-2 focus-visible:outline-offset-4 disabled:cursor-wait disabled:opacity-70',
]) }}>
    <span data-submit-idle>{{ $slot }}</span>
    <span data-submit-pending hidden>
        <span class="inline-flex items-center gap-2">
            <span aria-hidden="true" class="size-4 rounded-full border-2 border-current border-r-transparent motion-safe:animate-spin"></span>
            {{ $pendingLabel }}
        </span>
    </span>
</button>
<span class="sr-only" role="status" data-submit-status></span>
