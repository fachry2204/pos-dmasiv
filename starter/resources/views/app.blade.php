<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">\n    <meta name="theme-color" content="#f97316">\n    <link rel="manifest" href="/site.webmanifest">\n    <link rel="icon" type="image/svg+xml" href="/icon.svg">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ config('app.name', 'POS-DMASIV') }}</title>
    @vite(['starter/resources/css/app.css', 'starter/resources/js/app.js'])
</head>
<body>
    <div id="app"></div>
</body>
</html>
