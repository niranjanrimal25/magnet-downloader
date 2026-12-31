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
            <a class="btn ghost sm" style="margin-left:8px" href="{{ $download->magnet_uri }}" title="Opens your default torrent app (e.g. Neat Download Manager if set as default)">Open magnet in your downloader ↗</a>
        </p>
        <p class="small muted" style="margin:8px 0 0">
            Two steps: the server fetches the torrent once (above), then you pull the finished
            file to this device with the <b>⬇ Download</b> button — your browser, Neat Download
            Manager or IDM can take it over from there, with resume and multi-connection support.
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
                <span class="small">Download it straight to this device: your app (Neat Download Manager, IDM,
                Transmission…) fetches it from the swarm, just like opening the magnet there.</span>
                <div class="row-actions" style="margin-top:12px">
                    <a class="btn green" href="{{ $download->magnet_uri }}">⬇ Download with Neat / your app ↗</a>
                    <a class="btn" href="{{ route('downloads.torrent', $download) }}">⬇ .torrent file</a>
                    <form class="inline" method="POST" action="{{ route('downloads.resume', $download) }}">@csrf
                        <button class="btn ghost" type="submit">…or download via server instead</button>
                    </form>
                </div>
                <span class="small muted">Neat/IDM tip: “Download with your app” opens the magnet in your default
                torrent app. The .torrent file works everywhere — download it, then open it in your app.</span>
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
                                <a class="btn green sm" href="{{ route('downloads.files.download', [$download, $file]) }}">⬇ Download to this device</a>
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
            <p class="small muted" style="margin:12px 0 0">
                Tip: your browser extension for Neat Download Manager / IDM usually grabs
                <b>⬇ Download</b> automatically. Otherwise use <b>🔗 Copy direct link</b> and
                paste it into your download manager (New Task → URL) for resume + parallel connections.
            </p>
        @endif
    </section>
@endsection

@push('scripts')
<script>
    const downloadId = {{ $download->id }};
    const statusUrl = @json(route('downloads.status', $download));
    let currentStatus = @json($download->status->value);
    const isActiveInitially = @json($download->status->isActive());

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
            if (wasActive && !nowActive) { location.reload(); return; }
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
