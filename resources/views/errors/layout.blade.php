<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · {{ config('app.name') }}</title>
    <link rel="icon" href="{{ asset('images/favicon.png') }}">
    @vite(['resources/css/app.css'])
</head>
<body class="antialiased font-sans bg-gray-50 text-gray-900">
    <main class="min-h-screen flex items-center justify-center px-4">
        <div class="max-w-md text-center">
            <span class="mx-auto w-12 h-12 rounded-xl bg-primary-600 text-white grid place-items-center text-xl font-extrabold">S</span>
            <p class="mt-6 text-sm font-semibold text-primary-600">@yield('code')</p>
            <h1 class="mt-2 text-3xl font-bold tracking-tight">@yield('title')</h1>
            <p class="mt-3 text-gray-600">@yield('message')</p>
            <a href="{{ url('/') }}" class="mt-8 inline-block rounded-lg bg-primary-600 px-5 py-3 text-sm font-medium text-white hover:bg-primary-700">
                {{ __('Back to the start page') }}
            </a>
        </div>
    </main>
</body>
</html>
