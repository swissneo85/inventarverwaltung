<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>@yield('title') · {{ config('app.name', 'Inventarverwaltung') }}</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center;
               font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; background: #f3f4f6; color: #111827; padding: 1rem; }
        .karte { width: 100%; max-width: 24rem; background: #fff; border-radius: .75rem; padding: 1.75rem;
                 box-shadow: 0 1px 3px rgba(0,0,0,.1), 0 8px 24px rgba(0,0,0,.06); }
        h1 { font-size: 1.35rem; margin: 0 0 .75rem; }
        p { line-height: 1.45; margin: .5rem 0; }
        .klein { font-size: .85rem; color: #6b7280; }
        label { display: block; font-weight: 600; margin: 1rem 0 .35rem; }
        input[type=text], input[type=password] { width: 100%; padding: .65rem .75rem; font-size: 1rem;
                 border: 1px solid #d1d5db; border-radius: .5rem; }
        input:focus { outline: 2px solid #2563eb; outline-offset: 1px; }
        button { width: 100%; padding: .7rem; font-size: 1rem; font-weight: 600; border-radius: .5rem;
                 border: 1px solid transparent; cursor: pointer; margin-top: 1.25rem; }
        .haupt { background: #2563eb; color: #fff; }
        .haupt:hover { background: #1d4ed8; }
        .neben { background: #fff; color: #374151; border-color: #d1d5db; }
        .neben:hover { background: #f9fafb; }
        .knoepfe { display: flex; gap: .75rem; }
        .knoepfe form { flex: 1; }
        .fehler { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; border-radius: .5rem; padding: .6rem .75rem; margin-top: 1rem; }
        .link { background: none; border: none; color: #2563eb; padding: 0; margin: 0; width: auto; font-size: .85rem; font-weight: 400; text-decoration: underline; }
        ul { padding-left: 1.2rem; margin: .5rem 0; }
    </style>
</head>
<body>
    <main class="karte">
        @yield('inhalt')
    </main>
</body>
</html>
