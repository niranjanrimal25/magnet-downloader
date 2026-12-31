@extends('layouts.app')

@section('title', 'New download')

@section('content')
    <section class="card">
        <h1>Download from a magnet link</h1>
        <p class="muted" style="margin:0;line-height:1.6">
            Paste any <b>magnet:?xt=…</b> link and press Download. The server downloads the torrent
            (all pieces, any size — e.g. <span class="mono">movie.mkv · 1.9 GB</span>), and when it
            reaches 100% you press <b>Download</b> once more and the <b>whole file downloads directly
            in your browser</b> — no extra app or .torrent file needed.
        </p>

        <form class="magnet-form" method="POST" action="{{ route('downloads.store') }}" id="magnet-form">
            @csrf
            <textarea name="magnet" id="magnet-input" placeholder="magnet:?xt=urn:btih:…&amp;dn=…" required autofocus>{{ old('magnet') }}</textarea>
            <input type="hidden" name="preview_only" value="0">
            <label class="small muted" style="flex:1 1 100%">
                <input type="checkbox" name="preview_only" value="1">
                Preview only: show the file + total size (e.g. 1.9 GB) without downloading on the server,
                then download on this device with Neat/your app instead of the browser.
            </label>
            <button class="btn primary" type="submit" style="font-size:16px;padding:14px 26px">⬇ Download</button>
            <button class="btn ghost" type="button" id="paste-btn">Paste from clipboard</button>
        </form>
        <p class="small muted" style="margin:10px 0 0">
            Only download content you have the right to download. Speed depends on how many people are seeding it.
        </p>

        <div class="features">
            <div class="feature"><b>⚡ Fast</b><p aria2 tuned with 16 connections, DHT &amp; peer exchange. Parallel pieces, unlimited bandwidth by default.</p></div>
            <div class="feature"><b>💾 Any size</b><p>Preview shows the total file size instantly (1.9&nbsp;GB or 100&nbsp;GB). In server mode the engine writes straight to disk — no PHP limits either way.</p></div>
            <div class="feature"><b>↩️ Resumable</b><p>Pause, restart the app, keep going. Serving files supports HTTP range, so browsers &amp; players can resume/seek.</p></div>
        </div>
    </section>

    <h2>Your downloads</h2>
    <section class="card" style="padding-top:6px;padding-bottom:6px">
        @forelse($downloads as $download)
            @php($s = $download->status)
            <article class="dl-item" data-download-id="{{ $download->id }}" data-active="{{ $s->isActive() ? '1' : '0' }}">
                <div class="dl-head">
                    <div>
                        <a class="dl-name" href="{{ route('downloads.show', $download) }}">{{ $download->display_name }}</a>
                        <div class="small muted" style="margin-top:4px">
                            {{ $download->created_at->diffForHumans() }} · {{ $download->files_count }} file{{ $download->files_count === 1 ? '' : 's' }}
                            · <span class="mono">{{ $download->info_hash }}</span>
                        </div>
                    </div>
                    <span class="status st-{{ $s->value }}">{{ $s->label() }}</span>
                </div>

                <div class="progress" style="margin-top:13px" role="progressbar" aria-valuenow="{{ (int) $download->progress }}" aria-valuemin="0" aria-valuemax="100">
                    <i style="width:{{ $download->progress }}%"></i>
                </div>

                <div class="stats">
                    <span><b>{{ number_format($download->progress, 1) }}%</b></span>
                    <span>{{ \App\Models\Download::formatBytes($download->downloaded_bytes) }} of {{ $download->total_bytes > 0 ? \App\Models\Download::formatBytes($download->total_bytes) : '…' }}</span>
                    @if($s->isActive() && $download->download_speed > 0)
                        <span>⬇ {{ \App\Models\Download::formatBytes($download->download_speed) }}/s</span>
                        <span>ETA {{ \App\Models\Download::formatDuration($download->eta_seconds) }}</span>
                    @endif
                    @if($download->peers > 0)<span>👥 {{ $download->peers }} peers</span>@endif
                    @if($download->error_message)<span style="color:#ff9db0">{{ \Illuminate\Support\Str::limit($download->error_message, 90) }}</span>@endif
                </div>
            </article>
        @empty
            <div class="empty">
                <div style="font-size:34px;margin-bottom:8px">🧲</div>
                No downloads yet.<br>Paste a magnet link above to get started.
            </div>
        @endforelse
    </section>

    @if($downloads->hasPages())
        <div style="margin-top:18px">{{ $downloads->links() }}</div>
    @endif
@endsection

@push('scripts')
<script>
    document.getElementById('paste-btn')?.addEventListener('click', async () => {
        try {
            const text = await navigator.clipboard.readText();
            const box = document.getElementById('magnet-input');
            if (text) { box.value = text.trim(); box.focus(); }
        } catch (e) { /* clipboard API unavailable — user can paste manually */ }
    });

    // If anything is actively downloading, refresh the list periodically —
    // but never yank the page away while the user is typing/pasting a magnet.
    const anyActive = [...document.querySelectorAll('[data-download-id]')].some(el => el.dataset.active === '1');
    if (anyActive) setInterval(() => {
        const tag = document.activeElement?.tagName;
        if (tag !== 'TEXTAREA' && tag !== 'INPUT') location.reload();
    }, 15000);
</script>
@endpush
