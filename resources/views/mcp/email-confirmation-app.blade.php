<x-mcp::app :title="$title">
    <x-slot:head>
        <style>{!! $styles !!}</style>
        <script type="module">{!! $script !!}</script>
    </x-slot:head>

    <div id="mcp-ui" data-email-confirmation></div>
</x-mcp::app>
