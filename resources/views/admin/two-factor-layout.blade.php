<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>@yield('title') · CarYard Admin</title>
    @vite(['resources/css/app.css'])
</head>
<body class="bg-ivory">
    <main class="mx-auto flex min-h-dvh max-w-md flex-col justify-center gap-5 px-5 py-10">
        <div class="flex items-center gap-2"><img src="{{ asset('brand/svg/caryard-logo-horizontal.svg') }}" alt="CarYard" class="h-8 w-auto"> <span class="text-[12px] font-semibold text-muted">ADMIN</span></div>
        <div class="card flex flex-col gap-4 p-6">@yield('content')</div>
    </main>
</body>
</html>
