<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Magnet Downloader') · {{ config('app.name', 'Magnet Downloader') }}</title>
    <style>
        :root{
            --bg:#0b1020; --panel:#131a30; --panel2:#1a2340; --border:#263258;
            --text:#eef2ff; --muted:#9aa7c7; --accent:#7c5cff; --accent2:#00d4a6;
            --danger:#ff5c7a; --warn:#ffb020; --ok:#2ee59d;
            --radius:16px;
        }
        *{box-sizing:border-box}
        body{margin:0;font-family:ui-sans-system,system-ui,-apple-system,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;background:radial-gradient(1000px 500px at 20% -10%,#2a1a5e 0%,transparent 60%),radial-gradient(900px 500px at 90% -10%,#003d33 0%,transparent 55%),var(--bg);color:var(--text);min-height:100vh}
        a{color:#b7a8ff}
        .wrap{max-width:1020px;margin:0 auto;padding:24px 18px 56px}
        header.top{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:6px 0 22px;flex-wrap:wrap}
        .brand{display:flex;align-items:center;gap:12px;text-decoration:none;color:var(--text)}
        .brand .logo{width:44px;height:44px;border-radius:12px;display:grid;place-items:center;font-size:24px;background:linear-gradient(135deg,var(--accent),var(--accent2));box-shadow:0 8px 24px rgba(124,92,255,.35)}
        .brand strong{font-size:19px;letter-spacing:.2px}
        .brand span{display:block;font-size:12px;color:var(--muted);font-weight:400}
        .pill{display:inline-flex;align-items:center;gap:7px;padding:6px 12px;border-radius:999px;border:1px solid var(--border);background:var(--panel);font-size:12.5px;color:var(--muted)}
        .dot{width:8px;height:8px;border-radius:50%;background:var(--danger)}
        .dot.on{background:var(--ok);box-shadow:0 0 0 4px rgba(46,229,157,.15)}
        .card{background:linear-gradient(180deg,var(--panel2),var(--panel));border:1px solid var(--border);border-radius:var(--radius);padding:22px;box-shadow:0 18px 40px rgba(0,0,0,.35)}
        .alert{border-radius:12px;padding:13px 16px;margin:0 0 16px;font-size:14px;border:1px solid}
        .alert.success{background:rgba(46,229,157,.1);border-color:rgba(46,229,157,.4);color:#a9f5d3}
        .alert.error{background:rgba(255,92,122,.1);border-color:rgba(255,92,122,.45);color:#ffc2cd}
        .alert.warning{background:rgba(255,176,32,.1);border-color:rgba(255,176,32,.45);color:#ffe1a8}
        .alert code{background:rgba(0,0,0,.35);padding:2px 6px;border-radius:6px}
        h1{margin:0 0 8px;font-size:30px;line-height:1.15}
        h2{margin:26px 0 12px;font-size:18px}
        .muted{color:var(--muted)}
        .small{font-size:12.5px}
        .magnet-form{display:flex;gap:10px;flex-wrap:wrap;margin-top:18px}
        .magnet-form textarea{flex:1 1 100%;min-height:64px;resize:vertical;background:#0d1326;border:1px solid var(--border);border-radius:12px;color:var(--text);padding:14px 16px;font:14px/1.5 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace}
        .magnet-form textarea:focus{outline:2px solid var(--accent);border-color:transparent}
        .btn{display:inline-flex;align-items:center;gap:8px;border:0;border-radius:12px;padding:11px 18px;font-size:14px;font-weight:600;cursor:pointer;text-decoration:none;background:#232f55;color:var(--text)}
        .btn.primary{background:linear-gradient(135deg,var(--accent),#5a3dff);color:#fff;box-shadow:0 10px 22px rgba(124,92,255,.35)}
        .btn.green{background:linear-gradient(135deg,#00b894,#00d4a6);color:#04241c}
        .btn.danger{background:rgba(255,92,122,.12);color:#ff8fa3;border:1px solid rgba(255,92,122,.4)}
        .btn.ghost{background:transparent;border:1px solid var(--border);color:var(--muted)}
        .btn.sm{padding:7px 12px;font-size:13px;border-radius:9px}
        .btn:hover{filter:brightness(1.12)}
        form.inline{display:inline}
        .progress{height:12px;background:#0d1326;border:1px solid var(--border);border-radius:999px;overflow:hidden}
        .progress>i{display:block;height:100%;background:linear-gradient(90deg,var(--accent),var(--accent2));border-radius:999px;transition:width .6s ease}
        .status{display:inline-block;padding:3px 10px;border-radius:999px;font-size:12px;font-weight:700;letter-spacing:.2px}
        .st-downloading,.st-fetching_metadata{background:rgba(124,92,255,.18);color:#c4b5ff}
        .st-completed{background:rgba(46,229,157,.15);color:#7dffc9}
        .st-paused{background:rgba(255,176,32,.15);color:#ffd27d}
        .st-ready{background:rgba(0,212,166,.16);color:#5eead4}
        .st-queued{background:rgba(154,167,199,.15);color:#b9c4e2}
        .st-error{background:rgba(255,92,122,.15);color:#ff9db0}
        .dl-item{padding:18px 0;border-bottom:1px solid var(--border)}
        .dl-item:last-child{border-bottom:0}
        .dl-head{display:flex;justify-content:space-between;gap:14px;align-items:flex-start;flex-wrap:wrap}
        .dl-name{font-weight:700;font-size:16px;color:var(--text);text-decoration:none;word-break:break-word}
        .dl-name:hover{color:#b7a8ff}
        .stats{display:flex;gap:18px;flex-wrap:wrap;margin-top:10px;font-size:13px;color:var(--muted)}
        .stats b{color:var(--text);font-weight:600}
        .grid-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-top:16px}
        .stat{background:#0d1326;border:1px solid var(--border);border-radius:12px;padding:13px 15px}
        .stat .k{font-size:11.5px;text-transform:uppercase;letter-spacing:.6px;color:var(--muted)}
        .stat .v{font-size:17px;font-weight:700;margin-top:4px;word-break:break-word}
        table{width:100%;border-collapse:collapse;margin-top:8px}
        th,td{padding:11px 10px;text-align:left;border-bottom:1px solid var(--border);font-size:14px;vertical-align:middle}
        th{color:var(--muted);font-size:12px;text-transform:uppercase;letter-spacing:.5px}
        tr:last-child td{border-bottom:0}
        .mono{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:12.5px;word-break:break-all}
        .row-actions{display:flex;gap:8px;flex-wrap:wrap;margin-top:14px;align-items:center}
        .features{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px;margin-top:16px}
        .feature{background:rgba(255,255,255,.03);border:1px solid var(--border);border-radius:12px;padding:14px}
        .feature b{display:block;margin-bottom:5px}
        .feature p{margin:0;color:var(--muted);font-size:13px;line-height:1.5}
        footer{margin-top:34px;color:var(--muted);font-size:12.5px;text-align:center;line-height:1.7}
        .empty{padding:34px;text-align:center;color:var(--muted)}
        .back{font-size:14px;text-decoration:none}
        @media(max-width:640px){h1{font-size:24px}.card{padding:17px}}
    </style>
    @stack('styles')
</head>
<body>
<div class="wrap">
    <header class="top">
        <a class="brand" href="{{ route('downloads.index') }}">
            <span class="logo">🧲</span>
            <span><strong>Magnet Downloader</strong><span>Paste a magnet link — get the file, any size</span></span>
        </a>
        @isset($health)
            <span class="pill" title="{{ $health['binary'] ?? 'aria2c not found' }}">
                <span class="dot {{ ($health['running'] ?? false) ? 'on' : '' }}"></span>
                @if($health['running'] ?? false)
                    Engine running{{ isset($health['version']['version']) ? ' · aria2 '.$health['version']['version'] : '' }}
                @elseif($health['installed'] ?? false)
                    Engine stopped — starts on download
                @else
                    Engine not installed
                @endif
            </span>
        @endisset
    </header>

    @if(session('success'))
        <div class="alert success">{{ session('success') }}</div>
    @endif
    @if(session('error'))
        <div class="alert error">{{ session('error') }}</div>
    @endif
    @if($errors->any())
        <div class="alert error">
            @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
        </div>
    @endif

    @if(isset($health) && !($health['installed'] ?? false))
        <div class="alert warning">
            <strong>The aria2 download engine isn’t installed yet.</strong>
            {{ $health['hint'] ?? 'Install aria2, or run this app with Docker (docker compose up) — see the README.' }}
        </div>
    @elseif(isset($health) && ($health['installed'] ?? false) && !($health['running'] ?? false) && !empty($health['start_error'] ?? null))
        <div class="alert error">
            <strong>The aria2 engine could not be started:</strong>
            {{ $health['start_error'] }}
            Run <code>php artisan magnet:doctor</code> and check <code>storage/logs/aria2.log</code>.
        </div>
    @endif

    <main>
        @yield('content')
    </main>

    <footer>
        Downloads run in the background by the aria2 engine (not PHP),<br>
        so size is limited only by your disk — and speed by your connection and the swarm.<br>
        Run <code>php artisan magnet:doctor</code> if something looks wrong.
    </footer>
</div>
@stack('scripts')
</body>
</html>
