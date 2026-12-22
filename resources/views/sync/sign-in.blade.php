<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('core-web::sync.authorize_title') }}</title>
    <style>
        :root { color-scheme: light dark; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; font: 16px/1.5 system-ui, sans-serif; }
        main { width: min(24rem, calc(100vw - 3rem)); }
        h1 { font-size: 1.25rem; margin: 0 0 .5rem; }
        p { margin: 0 0 1.5rem; }
        a { display: block; margin-top: .75rem; padding: .75rem 1rem; border: 1px solid currentColor; border-radius: .5rem; color: inherit; text-align: center; text-decoration: none; }
        a:hover, a:focus-visible { text-decoration: underline; }
    </style>
</head>
<body>
    <main>
        <h1>{{ __('core-web::sync.authorize_title') }}</h1>
        <p>{{ __('core-web::sync.sign_in_first', ['site' => $site]) }}</p>
        <a href="{{ $cp }}">{{ __('core-web::sync.sign_in_cp') }}</a>
        <a href="{{ $staff }}">{{ __('core-web::sync.sign_in_staff') }}</a>
    </main>
</body>
</html>
