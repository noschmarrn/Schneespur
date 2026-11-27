<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('update.schema_title') }} – {{ config('app.name') }}</title>
    <style>
        body { font-family: system-ui, sans-serif; background: #f3f4f6; color: #111827; margin: 0; padding: 1rem; }
        main { max-width: 28rem; margin: 3rem auto; background: #fff; padding: 1.5rem; border-radius: .5rem; box-shadow: 0 1px 3px rgba(0,0,0,.15); }
        h1 { font-size: 1.25rem; margin-top: 0; }
        label { display: block; margin: .75rem 0 .25rem; }
        input { width: 100%; box-sizing: border-box; padding: .5rem; border: 1px solid #9ca3af; border-radius: .25rem; }
        button { margin-top: 1rem; padding: .6rem 1rem; border: 0; border-radius: .25rem; background: #1d4ed8; color: #fff; font-size: 1rem; cursor: pointer; }
        .error { background: #fee2e2; color: #991b1b; padding: .6rem; border-radius: .25rem; margin: 1rem 0; }
    </style>
</head>
<body>
<main>
    <h1>{{ config('app.name') }}: {{ __('update.schema_title') }}</h1>
    <p>{{ __('update.schema_intro') }}</p>

    @if (session('error'))
        <div class="error">{{ session('error') }}</div>
    @endif
    @foreach ($errors->all() as $message)
        <div class="error">{{ $message }}</div>
    @endforeach

    @if ($isAdmin)
        <form method="POST" action="{{ route('schema-update.run') }}" onsubmit="this.querySelector('button[type=submit]').disabled=true">
            @csrf
            <button type="submit">{{ __('update.schema_button') }}</button>
        </form>
    @else
        <h2 style="font-size:1rem">{{ __('update.schema_login') }}</h2>
        <form method="POST" action="{{ route('schema-update.login') }}" onsubmit="this.querySelector('button[type=submit]').disabled=true">
            @csrf
            <label for="email">{{ __('update.schema_email') }}</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus>
            <label for="password">{{ __('update.schema_password') }}</label>
            <input id="password" type="password" name="password" required>
            <button type="submit">{{ __('update.schema_login') }}</button>
        </form>
    @endif
</main>
</body>
</html>
