@extends('layouts.app')

@section('title', $download->display_name)

@section('content')
    <a class="back" href="{{ route('downloads.index') }}">← All downloads</a>

    <section class="card" style="margin-top:14px">
        <div class="dl-head">
            <h1 style="font-size:24px;max-width:720px;word-break:break-word">{{ $download->display_name }}</h1>
            <span class="status st-{{ $download->status->value }}" id="status-pill">{{ $download->status->label() }}</span>
        </div>

        <p class="small muted mono" style="margin:4px 0 0">
            Info hash: {{ $download->info_hash }}
            <button type="button" class="btn ghost sm" id="copy-magnet" style="margin-left:8px">Copy magnet link</button>
            <a class="btn ghost sm magnet-handoff" style="margin-left:8px" href="{{ $download->magnet_uri }}" title="Opens your default torrent app (e.g. Neat Download Manager if set as default)">Open magnet in your downloader ↗</a>
        </p>
        <p class="small muted" style="margin:8px 0 0">
            @if($download->status->value === 'ready')
                Preview only: this server fetched <b>just the metadata</b> (file list + total size above) —
                it did <b>not</b> download the torrent here. Use the green button below to download it
                on this device with your browser/app (Neat Download Manager, IDM, Transmission…).
            @elseif($download->isCompleted())
                Downloaded on this server — pull the finished file to this device with
                <b>⬇ Download to this device</b> below; your browser, Neat Download Manager or IDM
                can take it over from there, with resume and multi-connection support.
            @else
                The server is fetching this torrent to its disk (16 parallel connections, DHT + trackers,
                resumable). When it finishes, download or stream the file from here.
            @endif
        </p>
        <details style="margin-top:10px">
            <summary class="small muted" style="cursor:pointer">Full magnet link</summary>
            <p class="mono muted" style="word-break:break-all">{{ $download->magnet_uri }}</p>
        </details>

        <div class="progress" style="margin-top:18px;height:16px" role="progressbar" aria-valuenow="{{ (int) $download->progress }}">
            <i id="progress-bar" style="width:{{ $download->progress }}%"></i>
        </div>

        <div class="grid-stats">
            <div class="stat"><div class="k">Progress</div><div class="v" id="stat-progress">{{ number_format($download->progress, 1) }}%</div></div>
            <div class="stat"><div class="k">Downloaded</div><div class="v" id="stat-downloaded">{{ \App\Models\Download::formatBytes($download->downloaded_bytes) }}</div></div>
            <div class="stat"><div class="k">Total size</div><div class="v" id="stat-total">{{ $download->total_bytes > 0 ? \App\Models\Download::formatBytes($download->total_bytes) : '…' }}</div></div>
            <div class="stat"><div class="k">Download speed</div><div class="v" id="stat-speed">{{ \App\Models\Download::formatBytes($download->download_speed) }}/s</div></div>
            <div class="stat"><div class="k">Upload speed</div><div class="v" id="stat-upload">{{ \App\Models\Download::formatBytes($download->upload_speed) }}/s</div></div>
            <div class="stat"><div class="k">Peers / seeders</div><div class="v" id="stat-peers">{{ $download->peers }} / {{ $download->seeders }}</div></div>
            <div class="stat"><div class="k">Time remaining</div><div class="v" id="stat-eta">{{ \App\Models\Download::formatDuration($download->eta_seconds) }}</div></div>
            <div class="stat"><div class="k">Files</div><div class="v">{{ $download->files->count() }}</div></div>
        </div>

        @if($download->status->value === 'fetching_metadata')
            <div class="alert warning" style="margin-top:18px" id="metadata-note">
                Fetching torrent metadata from peers… the file list and total size appear as soon
                as the metadata arrives, then it pauses here — the actual download happens on your
                device. On unpopular torrents this can take a minute.
            </div>
        @endif

        @if($download->error_message)
            <div class="alert error" style="margin-top:18px">{{ $download->error_message }}</div>
        @endif

        @if($download->status->value === 'ready')
            <div class="alert success" style="margin-top:18px">
                <strong>✅ Ready — {{ $download->files->count() }} file{{ $download->files->count() === 1 ? '' : 's' }} ·
                    {{ \App\Models\Download::formatBytes($download->total_bytes) }} total — not downloaded on this server.</strong><br>
                <span class="small">Press the green button: the server downloads the torrent first,
                then <b>this browser automatically downloads the whole file</b> ({{\App\Models\Download::formatBytes($download->total_bytes)}})
                as soon as it reaches 100%. No Neat/.torrent step needed.</span>
                <div class="row-actions" style="margin-top:12px">
                    <form class="inline" method="POST" action="{{ route('downloads.resume', $download) }}">@csrf
                        <button class="btn green browser-whole-download" type="submit">⬇ Download whole file in browser · {{\App\Models\Download::formatBytes($download->total_bytes)}}</button>
                    </form>
                    <form class="inline" method="POST" action="{{ route('downloads.open-in-app', $download) }}">@csrf
                        <button class="btn ghost sm" type="submit">Open in Neat on this Mac</button>
                    </form>
                    <a class="btn ghost sm magnet-handoff" href="{{ $download->magnet_uri }}">Open magnet link ↗</a>
                    <a class="btn ghost sm" href="{{ route('downloads.torrent', $download) }}">⬇ .torrent file only</a>
                </div>
                <span class="small muted">Why the <span class="mono">.torrent</span> file alone looked “wrong”:
                it is <b>not</b> the movie — it's a small instruction file (names, sizes, piece hashes, trackers).
                A browser can't fetch torrent pieces, so something must open it: the green button opens it
                directly in Neat on this Mac (localhost only) and Neat downloads the whole file.
                The magnet link only works if an app registered itself for <span class="mono">magnet:</span> links;
                the <span class="mono">.torrent</span> button works everywhere — download it, then open it in your app.</span>
                <p id="magnet-fallback-msg" class="small" style="margin:10px 0 0" hidden>
                    No app opened (macOS/browser has no app registered for <span class="mono">magnet:</span> links) —
                    so we downloaded the <b>.torrent file</b> instead. Open it with Neat Download Manager
                    (double-click it), and Neat will download the full file on this device.
                    Tip: right-click any downloaded <span class="mono">.torrent</span> → Get Info → Open with →
                    Neat Download Manager → Change All, so it opens there automatically next time.
                </p>
            </div>
        @endif

        <div class="row-actions">
            @if($download->status->isActive())
                <form class="inline" method="POST" action="{{ route('downloads.pause', $download) }}">@csrf
                    <button class="btn">⏸ Pause</button>
                </form>
            @endif

            @if($download->status->value === 'paused')
                <form class="inline" method="POST" action="{{ route('downloads.resume', $download) }}">@csrf
                    <button class="btn green">▶ Resume</button>
                </form>
            @endif

            @if($download->status->value === 'error')
                <form class="inline" method="POST" action="{{ route('downloads.retry', $download) }}">@csrf
                    <button class="btn primary">↻ Retry</button>
                </form>
            @endif

            <form class="inline" method="POST" action="{{ route('downloads.destroy', $download) }}"
                  onsubmit="return confirm('Remove this download?');">
                @csrf @method('DELETE')
                <label class="small muted" style="margin-right:10px">
                    <input type="checkbox" name="delete_files" value="1" checked> also delete files from disk
                </label>
                <button class="btn danger" type="submit">🗑 Remove</button>
            </form>
        </div>

        <h2>Files</h2>
        @if($download->files->isEmpty())
            <p class="muted">No file information yet — it appears once metadata is fetched from the swarm.</p>
        @else
            <div style="overflow-x:auto">
            <table>
                <thead><tr><th>File</th><th>Size</th><th>Downloaded</th><th></th></tr></thead>
                <tbody>
                @foreach($download->files as $file)
                    <tr>
                        <td class="mono">{{ $file->path }}</td>
                        <td style="white-space:nowrap">{{ \App\Models\Download::formatBytes($file->size) }}</td>
                        <td style="white-space:nowrap">{{ \App\Models\Download::formatBytes($file->completed_bytes) }}</td>
                        <td style="white-space:nowrap;text-align:right">
                            @if($download->isCompleted())
                                <a class="btn green sm file-download-link" href="{{ route('downloads.files.download', [$download, $file]) }}">⬇ Download whole file in browser · {{ \App\Models\Download::formatBytes($file->size) }}</a>
                                <button type="button" class="btn sm copy-direct-link" data-url="{{ route('downloads.files.download', [$download, $file]) }}">🔗 Copy direct link</button>
                                <a class="btn ghost sm" href="{{ route('downloads.files.download', [$download, $file]) }}?inline=1" target="_blank" rel="noopener">▶ Stream</a>
                            @elseif($download->status->value === 'ready')
                                <span class="muted small">⬆ download via your app (above)</span>
                            @else
                                <span class="muted small">available when complete</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            </div>
            @if($download->isCompleted())
            <p class="small muted" style="margin:12px 0 0">
                Tip: your browser extension for Neat Download Manager / IDM usually grabs
                <b>⬇ Download to this device</b> automatically. Otherwise use <b>🔗 Copy direct link</b> and
                paste it into your download manager (New Task → URL) for resume + parallel connections.
            </p>
            @endif
        @endif
    </section>
@endsection

@push('scripts')
<script>
    const downloadId = {{ $download->id }};
    const statusUrl = @json(route('downloads.status', $download));
    const torrentUrl = @json(route('downloads.torrent', $download));

    // One-click whole-file download: when the user presses
    // "Download whole file in browser" on a Ready (preview) entry,
    // remember it. The server then fetches the torrent; the moment
    // polling sees 100%, automatically start the browser download
    // of the finished file — no second click, no Neat/.torrent step.
    const autoKey = 'magnet-autodownload-' + downloadId;
    document.querySelectorAll('.browser-whole-download').forEach(btn => {
        btn.addEventListener('click', () => {
            try { localStorage.setItem(autoKey, '1'); } catch (e) { /* private mode */ }
        });
    });

    function maybeAutoDownload(files) {
        let wanted = false;
        try { wanted = localStorage.getItem(autoKey) === '1'; } catch (e) { /* ignore */ }
        if (!wanted || !files) return false;

        const file = files.find(f => f.download_url);
        if (!file) return false;

        try { localStorage.removeItem(autoKey); } catch (e) { /* ignore */ }

        const a = document.createElement('a');
        a.href = file.download_url;
        document.body.appendChild(a);
        a.click();
        a.remove();
        return true;
    }

    let currentStatus = @json($download->status->value);
    const isActiveInitially = @json($download->status->isActive());

    // Returning to an already-completed page with a pending
    // auto-download (e.g. the tab was closed mid-fetch): fire once.
    if (currentStatus === 'completed') {
        const link = document.querySelector('.file-download-link');
        if (link) maybeAutoDownload([{ download_url: link.href }]);
    }

    // "Download with your app": navigate to the magnet: link so the OS
    // opens the default torrent app (Neat...) — BUT only if some app has
    // registered the magnet scheme. On many systems (esp. macOS) none
    // has, and the browser silently does nothing. Detect that (page
    // never loses focus / hides within ~2s) and fall back to downloading
    // the .torrent file, which always works: open it in your app.
    document.querySelectorAll('.magnet-handoff').forEach(btn => {
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            const magnet = btn.getAttribute('href');
            if (!magnet) return;

            let appOpened = false;
            const markOpened = () => { appOpened = true; };
            const onVisibility = () => { if (document.hidden) markOpened(); };
            window.addEventListener('blur', markOpened, { once: true });
            document.addEventListener('visibilitychange', onVisibility);

            window.location.href = magnet;

            if (currentStatus !== 'ready') return;

            setTimeout(() => {
                window.removeEventListener('blur', markOpened);
                document.removeEventListener('visibilitychange', onVisibility);
                if (appOpened || document.hidden) return;

                const msg = document.getElementById('magnet-fallback-msg');
                if (msg) msg.hidden = false;

                const a = document.createElement('a');
                a.href = torrentUrl;
                document.body.appendChild(a);
                a.click();
                a.remove();
            }, 2000);
        });
    });

    document.getElementById('copy-magnet')?.addEventListener('click', async (e) => {
        try {
            await navigator.clipboard.writeText(@json($download->magnet_uri));
            e.target.textContent = 'Copied ✓';
            setTimeout(() => e.target.textContent = 'Copy magnet link', 2000);
        } catch (err) { /* ignore */ }
    });

    // Copy a file's direct link so it can be pasted into a download
    // manager (Neat Download Manager, IDM, FDM...) for a fast,
    // resumable, multi-connection transfer to this device.
    document.querySelectorAll('.copy-direct-link').forEach(btn => {
        btn.addEventListener('click', async () => {
            const original = btn.textContent;
            try {
                await navigator.clipboard.writeText(new URL(btn.dataset.url, location.href).href);
                btn.textContent = 'Copied ✓ paste into Neat/IDM';
            } catch (err) {
                btn.textContent = 'Copy failed — right-click Download → Copy link';
            }
            setTimeout(() => btn.textContent = original, 2500);
        });
    });

    function setText(id, value) { const el = document.getElementById(id); if (el) el.textContent = value; }

    async function poll() {
        try {
            const res = await fetch(statusUrl, { headers: { 'Accept': 'application/json' } });
            if (!res.ok) return;
            const d = await res.json();

            const bar = document.getElementById('progress-bar');
            if (bar) { bar.style.width = d.progress + '%'; bar.parentElement.setAttribute('aria-valuenow', Math.round(d.progress)); }
            setText('stat-progress', Number(d.progress).toFixed(1) + '%');
            setText('stat-downloaded', d.downloaded_formatted);
            setText('stat-total', d.total_bytes > 0 ? d.total_formatted : '…');
            setText('stat-speed', d.download_speed_formatted);
            setText('stat-upload', d.upload_speed_formatted);
            setText('stat-peers', d.peers + ' / ' + d.seeders);
            setText('stat-eta', d.eta_formatted);

            const pill = document.getElementById('status-pill');
            if (pill && d.status_label) {
                pill.textContent = d.status_label;
                pill.className = 'status st-' + d.status;
            }

            const wasActive = ['queued', 'fetching_metadata', 'downloading'].includes(currentStatus);
            const nowActive = ['queued', 'fetching_metadata', 'downloading'].includes(d.status);
            currentStatus = d.status;

            // Reload once when it finishes (or fails) so the file
            // download/stream buttons rendered server-side appear.
            // If the user asked for the whole file in the browser,
            // start that download first, then reload a moment later.
            if (wasActive && !nowActive) {
                if (d.status === 'completed' && maybeAutoDownload(d.files)) {
                    setTimeout(() => location.reload(), 1200);
                    return;
                }
                location.reload(); return;
            }
            // Also reload when we transition from fetching_metadata ->
            // downloading so the file list shows up promptly.
            if (nowActive && d.files && d.files.length > 0 && document.querySelectorAll('tbody tr').length === 0) {
                location.reload(); return;
            }
        } catch (e) { /* engine/page hiccup — keep polling */ }
    }

    if (isActiveInitially) setInterval(poll, 2000);
</script>
@endpush
