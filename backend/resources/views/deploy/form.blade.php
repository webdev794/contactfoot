<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    @include('partials.favicon')
    <title>Contactfoot - finish update</title>
    <style>
        body { font-family: system-ui, sans-serif; max-width: 46rem; margin: 2rem auto; padding: 0 1rem; color: #10201a; }
        h1 { font-size: 1.4rem; }
        label { display: block; margin: .8rem 0 .3rem; font-weight: 600; }
        input[type=password] { width: 100%; padding: .6rem; font-size: 1rem; box-sizing: border-box; }
        button { margin-top: 1rem; padding: .7rem 1.4rem; font-size: 1rem; font-weight: 700; background: #0d5c3f; color: #fff; border: 0; border-radius: .4rem; cursor: pointer; }
        .hint { color: #555; font-size: .9rem; }
        .ok { color: #0d5c3f; } .fail { color: #b00020; }
        pre { background: #f3f5f4; padding: .7rem; overflow-x: auto; white-space: pre-wrap; font-size: .85rem; }
    </style>
</head>
<body>
    <h1>Contactfoot - finish an update</h1>
    <p class="hint">Run this once after uploading and extracting a release. It updates the database
        (migrate), links the uploads folder (storage:link) and clears the caches (optimize:clear).</p>

    @if (! is_null($ok))
        <h2 class="{{ $ok ? 'ok' : 'fail' }}">{{ $ok ? 'Done: all steps worked.' : 'A step failed: see below.' }}</h2>
        @foreach ($steps as $step)
            <h3 class="{{ $step['ok'] ? 'ok' : 'fail' }}">{{ $step['ok'] ? 'OK' : 'FAILED' }} - php artisan {{ $step['command'] }}</h3>
            <pre>{{ $step['output'] !== '' ? $step['output'] : '(no output)' }}</pre>
        @endforeach
        <hr>
    @endif

    <form method="post" action="{{ $action }}">
        <input type="text" name="username" value="contactfoot-deploy" autocomplete="username" hidden>
        <label for="token">Deploy token (DEPLOY_TOKEN from the server's .env file)</label>
        <input id="token" name="token" type="password" required autocomplete="current-password">
        @if ($canSeed)
            <label><input type="checkbox" name="seed" value="1"> Also add the demo data and move its deadlines ahead (db:seed + demo:refresh-dates; test site only, never on the live site)</label>
        @endif
        <button type="submit">Run update steps</button>
    </form>
</body>
</html>
