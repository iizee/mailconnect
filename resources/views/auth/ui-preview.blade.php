<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Local UI preview | Zaksys Mail Connect</title>
    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/mcp-ui/main.tsx'])
</head>
<body>
    <div id="mcp-ui"></div>
</body>
</html>
