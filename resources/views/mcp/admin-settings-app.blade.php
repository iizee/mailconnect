<x-mcp::app :title="$title">
    <x-slot:head>
        <style>{!! $styles !!}</style>
        <script type="module">{!! $script !!}</script>
    </x-slot:head>

    <div id="mcp-ui" data-mcp-app></div>
</x-mcp::app>
