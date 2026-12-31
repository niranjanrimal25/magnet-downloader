<?php

namespace App\Services;

use App\Enums\DownloadStatus;
use App\Models\Download;
use App\Models\DownloadFile;
use App\Services\Aria2\Aria2Engine;
use App\Services\Aria2\Aria2RpcException;
use App\Services\Aria2\EngineNotInstalledException;
use App\Support\MagnetUri;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

class DownloadService
{
    public function __construct(private readonly Aria2Engine $engine)
    {
    }

    // -- Creation -----------------------------------------------------------

    /**
     * Create (or return the existing) download for a magnet link and
     * hand it to aria2 right away.
     *
     * Default: aria2 downloads the full torrent on this server
     * (16 parallel connections, resumable), then the finished file
     * is served straight to the user's browser/download manager.
     *
     * Preview-only (opt-in): aria2 fetches only the .torrent
     * metadata, then pauses — the server shows one total file (e.g.
     * "movie.mkv · 1.9 GB") WITHOUT downloading the torrent here,
     * and the user downloads it on their own device via the magnet
     * link / .torrent file in their own app (Neat...).
     */
    public function createFromMagnet(string $rawMagnet, bool $previewOnly = false): Download
    {
        $parsed = MagnetUri::parse($rawMagnet);

        $existing = Download::query()->where('info_hash', $parsed['info_hash'])->first();
        if ($existing !== null) {
            return $existing;
        }

        $basePath = rtrim($this->engine->downloadPath(), DIRECTORY_SEPARATOR);

        $download = Download::create([
            'info_hash' => $parsed['info_hash'],
            'magnet_uri' => $parsed['magnet_uri'],
            'name' => $parsed['name'],
            'status' => DownloadStatus::Queued,
            'save_path' => $basePath.DIRECTORY_SEPARATOR.$parsed['info_hash'],
            'total_bytes' => $parsed['exact_length'] ?? 0,
            'metadata' => [
                'trackers' => $parsed['trackers'],
                'is_v2' => $parsed['is_v2'],
                'exact_length' => $parsed['exact_length'],
                'preview_only' => $previewOnly,
            ],
        ]);

        try {
            $this->start($download);
        } catch (EngineNotInstalledException) {
            // start() already recorded the reason on the model.
        } catch (Aria2RpcException $e) {
            Log::warning('Could not hand magnet to aria2 immediately, it will be retried.', [
                'download_id' => $download->id,
                'error' => $e->getMessage(),
            ]);
            // Left as "queued": the scheduler / a queue worker will retry.
        }

        return $download->refresh();
    }

    // -- Engine control -----------------------------------------------------

    public function start(Download $download): Download
    {
        try {
            $this->engine->ensureRunning();
        } catch (EngineNotInstalledException $e) {
            $download->forceFill([
                'status' => DownloadStatus::Error,
                'error_message' => $e->getMessage(),
            ])->save();

            return $download;
        } catch (Aria2RpcException $e) {
            // Record WHY on the download so the page shows the reason
            // instead of sitting on "Queued" forever. Status stays
            // queued, so the scheduler/page polling will keep retrying
            // and clear the message once aria2 starts successfully.
            $download->forceFill(['error_message' => $e->getMessage()])->save();

            throw $e;
        }

        @mkdir($download->save_path, 0775, true);

        // If aria2 already knows this download, resume/sync instead of
        // adding a duplicate.
        if (is_string($download->engine_gid) && $download->engine_gid !== '') {
            $current = $this->engine->tellStatus($download->engine_gid);

            if ($current !== null && ! in_array($current['status'] ?? '', ['error', 'removed'], true)) {
                if (($current['status'] ?? '') === 'paused') {
                    $this->engine->resume($download->engine_gid);
                }

                return $this->sync($download);
            }

            // Stale/failed GID from a previous daemon lifetime.
            $this->engine->remove($download->engine_gid);
            $download->engine_gid = null;
        }

        $trackers = array_values(array_unique(array_merge(
            (array) ($download->metadata['trackers'] ?? []),
            (array) config('magnet.default_trackers', [])
        )));

        $magnetUri = MagnetUri::withTrackers($download->magnet_uri, $trackers);

            $gid = $this->engine->addMagnet(
                $magnetUri,
                (string) $download->save_path,
                (bool) ($download->metadata['preview_only'] ?? false)
            );

        $download->forceFill([
            'engine_gid' => $gid,
            'status' => $download->total_bytes > 0 ? DownloadStatus::Downloading : DownloadStatus::FetchingMetadata,
            'error_message' => null,
        ])->save();

        return $this->sync($download);
    }

    public function pause(Download $download): Download
    {
        if ($download->engine_gid) {
            try {
                $this->engine->ensureRunning();
                $this->engine->pause($download->engine_gid);
            } catch (\Throwable $e) {
                Log::warning('Pause failed: '.$e->getMessage());
            }
        }

        $download->forceFill([
            'status' => DownloadStatus::Paused,
            'download_speed' => 0,
            'upload_speed' => 0,
            'eta_seconds' => null,
        ])->save();

        return $download;
    }

    public function resume(Download $download): Download
    {
        // Resuming means "download the full torrent on this server
        // now" — cancel preview-only mode so sync won't re-pause it.
        $metadata = $download->metadata ?? [];
        $metadata['preview_only'] = false;

        $download->forceFill([
            'error_message' => null,
            'metadata' => $metadata,
        ])->save();

        if (! $download->engine_gid) {
            return $this->start($download);
        }

        try {
            $this->engine->ensureRunning();
            $this->engine->resume($download->engine_gid);
        } catch (EngineNotInstalledException $e) {
            $download->forceFill([
                'status' => DownloadStatus::Error,
                'error_message' => $e->getMessage(),
            ])->save();

            return $download;
        }

        $download->forceFill([
            'status' => $download->total_bytes > 0 ? DownloadStatus::Downloading : DownloadStatus::FetchingMetadata,
        ])->save();

        return $this->sync($download);
    }

    /**
     * Remove from aria2 and (optionally) delete the files from disk.
     */
    public function deleteDownload(Download $download, bool $deleteFiles): void
    {
        if ($download->engine_gid) {
            try {
                $this->engine->remove($download->engine_gid);
            } catch (\Throwable $e) {
                Log::warning('Could not remove download from aria2: '.$e->getMessage());
            }
        }

        $savePath = $download->save_path;
        $download->delete();

        if ($deleteFiles && is_string($savePath) && $savePath !== '') {
            $this->deleteDirectoryIfInsideDownloadPath($savePath);
        }
    }

    // -- Synchronisation ----------------------------------------------------

    /**
     * Pull the latest state for one download from aria2.
     */
    public function sync(Download $download): Download
    {
        if (! $download->engine_gid) {
            if ($download->status->isActive() || $this->isMetadataOnlyCompletion($download)) {
                try {
                    return $this->start($download);
                } catch (\Throwable) {
                    return $download;
                }
            }

            return $download;
        }

        // Completed is allowed through so a download falsely marked
        // complete during aria2's metadata phase can self-heal by
        // following followedBy to the real torrent GID (see below).
        // A genuinely completed download simply re-confirms complete.
        if (! $download->status->isActive()
            && $download->status !== DownloadStatus::Paused
            && $download->status !== DownloadStatus::Ready
            && $download->status !== DownloadStatus::Completed) {
            return $download;
        }

        try {
            $this->engine->ensureRunning();
            $status = $this->engine->tellStatus($download->engine_gid);
        } catch (EngineNotInstalledException $e) {
            $download->forceFill([
                'status' => DownloadStatus::Error,
                'error_message' => $e->getMessage(),
            ])->save();

            return $download;
        } catch (\Throwable $e) {
            Log::warning('aria2 sync failed for download '.$download->id.': '.$e->getMessage());

            return $download;
        }

        if ($status === null) {
            // aria2 restarted and forgot this GID. Re-add the magnet —
            // aria2 resumes from the partial files already on disk.
            // (Also for a false "completed" that only ever got metadata.)
            if ($download->status->isActive() || $this->isMetadataOnlyCompletion($download)) {
                $download->engine_gid = null;
                $download->save();

                try {
                    return $this->start($download);
                } catch (\Throwable) {
                    return $download;
                }
            }

            return $download;
        }

        // aria2 magnet flow: the GID we added first downloads only the
        // .torrent metadata (single "[METADATA]..." pseudo-file), then
        // aria2 starts a NEW GID for the real torrent and exposes it as
        // 'followedBy' on the metadata GID. Switch our stored GID to
        // the real one and continue with its status in this same sync.
        for ($hop = 0; $hop < 3; $hop++) {
            $followedBy = $status['followedBy'] ?? null;
            if (is_array($followedBy)) {
                $followedBy = $followedBy[0] ?? null;
            }

            if (! is_string($followedBy) || $followedBy === '' || $followedBy === $download->engine_gid) {
                break;
            }

            $metadataGid = (string) $download->engine_gid;
            $download->forceFill(['engine_gid' => $followedBy])->save();
            $this->engine->removeResult($metadataGid);

            try {
                $next = $this->engine->tellStatus($followedBy);
            } catch (\Throwable) {
                break;
            }

            if ($next === null) {
                break;
            }

            $status = $next;
        }

        // Preview mode backup: aria2's pause-metadata should already
        // have paused the real GID, but if this aria2 build ignored it
        // and the torrent started running, pause it now that we have
        // the real file list — before applying status, so the page
        // goes straight to "Ready" with the total size known.
        if ($this->shouldPauseForPreview($download, $status)) {
            try {
                $this->engine->pause((string) $download->engine_gid);
                $pausedStatus = $this->engine->tellStatus((string) $download->engine_gid);
                if (is_array($pausedStatus)) {
                    $status = $pausedStatus;
                }
            } catch (\Throwable $e) {
                Log::warning('Could not pause preview download '.$download->id.': '.$e->getMessage());
            }
        }

        $this->applyStatus($download, $status);

        return $download->refresh();
    }

    public function syncAllActive(): int
    {
        $downloads = Download::query()
            ->whereIn('status', [
                DownloadStatus::Queued->value,
                DownloadStatus::FetchingMetadata->value,
                DownloadStatus::Downloading->value,
                DownloadStatus::Ready->value,
            ])
            ->get();

        // Self-heal downloads falsely marked complete during aria2's
        // magnet-metadata phase (only a [METADATA] pseudo-file, or no
        // files at all): syncing follows followedBy to the real GID.
        $stuckCompleted = Download::query()
            ->where('status', DownloadStatus::Completed->value)
            ->with('files')
            ->get()
            ->filter(fn (Download $d) => $this->isMetadataOnlyCompletion($d));

        $all = $downloads->concat($stuckCompleted)->unique('id');

        foreach ($all as $download) {
            $this->sync($download);
        }

        return $all->count();
    }

    /**
     * True when a "completed" download never actually got torrent
     * content — its only file(s) are aria2's [METADATA] placeholder,
     * or it has no files at all (pre-fix metadata-phase race).
     */
    private function isMetadataOnlyCompletion(Download $download): bool
    {
        if ($download->status !== DownloadStatus::Completed) {
            return false;
        }

        $files = $download->files;

        if ($files->isEmpty()) {
            return true;
        }

        return $files->every(
            fn (DownloadFile $file) => str_starts_with(basename($file->path), '[METADATA]')
        );
    }

    // -- Files on disk --------------------------------------------------------

    /**
     * Resolve a file's real path, refusing anything outside the
     * download directory (path-traversal protection).
     */
    public function resolveFilePath(Download $download, DownloadFile $file): string
    {
        $base = realpath((string) $download->save_path);
        if ($base === false) {
            throw new \RuntimeException('Download directory does not exist yet.');
        }

        $candidate = $base.DIRECTORY_SEPARATOR.ltrim($file->path, DIRECTORY_SEPARATOR);
        $real = realpath($candidate);

        if ($real === false) {
            throw new \RuntimeException('File not found on disk.');
        }

        if ($real !== $base && ! str_starts_with($real, $base.DIRECTORY_SEPARATOR)) {
            throw new \RuntimeException('Invalid file path.');
        }

        return $real;
    }

    public function engineHealth(): array
    {
        $installed = $this->engine->isInstalled();
        $running = $installed ? $this->engine->isRunning() : false;

        return [
            'installed' => $installed,
            'running' => $running,
            'binary' => $this->engine->binaryPath(),
            'version' => $running ? $this->engine->version() : null,
            'global' => $running ? $this->engine->globalStat() : [],
            'hint' => $installed ? null : $this->engine->installHint(),
        ];
    }

    // -- Internals ------------------------------------------------------------

    /**
     * Preview mode: metadata is in (real file list known) but aria2
     * is running the torrent anyway — pause it so nothing downloads
     * on this server beyond the metadata.
     */
    private function shouldPauseForPreview(Download $download, array $status): bool
    {
        if (! ($download->metadata['preview_only'] ?? false)) {
            return false;
        }

        if (! in_array($status['status'] ?? '', ['active', 'waiting'], true)) {
            return false;
        }

        $files = is_array($status['files'] ?? null) ? $status['files'] : [];

        foreach ($files as $file) {
            if (is_array($file) && ! str_starts_with(basename((string) ($file['path'] ?? '')), '[METADATA]')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Path to the .torrent file aria2 saved for this magnet
     * ("<infohash>.torrent" in the download directory), if present.
     * Serving this lets the user's own client (Neat, Transmission,
     * qBittorrent...) download the torrent directly on their device.
     */
    public function torrentFilePath(Download $download): ?string
    {
        $base = realpath((string) $download->save_path);
        if ($base === false) {
            return null;
        }

        $candidates = [
            $base.DIRECTORY_SEPARATOR.$download->info_hash.'.torrent',
        ];

        foreach (glob($base.DIRECTORY_SEPARATOR.'*.torrent') ?: [] as $found) {
            $candidates[] = $found;
        }
        foreach (glob($base.DIRECTORY_SEPARATOR.'*'.DIRECTORY_SEPARATOR.'*.torrent') ?: [] as $found) {
            $candidates[] = $found;
        }

        foreach (array_unique($candidates) as $candidate) {
            $real = realpath($candidate);
            if ($real !== false && is_file($real)
                && ($real === $base || str_starts_with($real, $base.DIRECTORY_SEPARATOR))) {
                return $real;
            }
        }

        return null;
    }

    /**
     * Open this download's .torrent file in a downloader app running
     * on THIS machine (localhost use only — the caller enforces that).
     *
     * This is what makes "click Download → Neat starts downloading
     * the whole file" work on a personal/local install: browsers
     * cannot launch a magnet: handler that isn't registered, but the
     * local server can hand the .torrent file to the app directly
     * (macOS `open -a <app> <file>`, Linux `xdg-open <file>`).
     *
     * @throws \RuntimeException with a user-facing explanation
     */
    public function openTorrentInLocalApp(Download $download): void
    {
        $torrentPath = $this->torrentFilePath($download);

        if ($torrentPath === null) {
            throw new \RuntimeException('The .torrent file is not available yet — wait for metadata fetching to finish.');
        }

        $app = trim((string) config('magnet.local_downloader_app', ''));

        $command = match (PHP_OS_FAMILY) {
            'Darwin' => ['open', '-a', $app !== '' ? $app : 'Neat Download Manager', $torrentPath],
            'Linux' => $app !== '' ? ['open', '-a', $app, $torrentPath] : ['xdg-open', $torrentPath],
            default => throw new \RuntimeException(
                'Opening the torrent in a local app is supported on macOS/Linux servers only. '
                .'Download the .torrent file and open it in your downloader instead.'
            ),
        };

        $process = new Process($command, null, null, null, 15);
        $process->run();

        if (! $process->isSuccessful()) {
            $detail = trim($process->getErrorOutput()) ?: trim($process->getOutput());

            throw new \RuntimeException(
                'Could not open the torrent in your downloader'
                .($app !== '' || PHP_OS_FAMILY === 'Darwin' ? ' ('.$command[2].')' : '')
                .'. Is it installed? You can also download the .torrent file below and open it manually.'
                .($detail !== '' ? ' ('.$detail.')' : '')
            );
        }
    }

    private function applyStatus(Download $download, array $status): void
    {
        $ariaStatus = (string) ($status['status'] ?? 'active');
        $allFiles = is_array($status['files'] ?? null) ? $status['files'] : [];
        $btInfo = is_array($status['bittorrent']['info'] ?? null) ? $status['bittorrent']['info'] : [];

        // aria2's magnet flow starts with a temporary metadata-only
        // download whose single "file" is a synthetic [METADATA]...
        // placeholder (~75 KB of .torrent data). It is NOT torrent
        // content: exclude it from files, totals and completion.
        $files = array_values(array_filter(
            $allFiles,
            fn (mixed $f) => is_array($f) && ! str_starts_with(basename((string) ($f['path'] ?? '')), '[METADATA]')
        ));

        $hasMetadata = $files !== []
            || ($btInfo['name'] ?? '') !== ''
            || ($btInfo['mode'] ?? '') !== ''
            || ! empty($status['followedBy']);

        $mapped = DownloadStatus::fromAria2($ariaStatus, $hasMetadata);

        // Never mark complete on the metadata phase alone.
        if ($mapped === DownloadStatus::Completed && $files === []) {
            $mapped = DownloadStatus::FetchingMetadata;
        }

        // Preview mode: a paused torrent with metadata known is
        // "Ready" — the user downloads it on their own device.
        if ($mapped === DownloadStatus::Paused
            && ($download->metadata['preview_only'] ?? false)) {
            $mapped = DownloadStatus::Ready;
        }

        if ($files !== []) {
            $total = (int) ($status['totalLength'] ?? 0);
            if ($total === 0) {
                $total = array_sum(array_map(
                    fn (array $f) => (int) ($f['length'] ?? 0),
                    $files
                ));
            }
            $downloaded = (int) ($status['completedLength'] ?? 0);
        } else {
            // No real files (yet): keep whatever we already know
            // instead of adopting the metadata phase's small totals.
            $total = (int) $download->total_bytes;
            $downloaded = (int) $download->downloaded_bytes;
        }
        $speed = (int) ($status['downloadSpeed'] ?? 0);

        $progress = $total > 0
            ? min(100.0, round($downloaded / $total * 100, 2))
            : ($mapped === DownloadStatus::Completed ? 100.0 : (float) $download->progress);

        $eta = null;
        if ($speed > 0 && $total > $downloaded) {
            $eta = (int) ceil(($total - $downloaded) / $speed);
        }

        $errorMessage = null;
        if ($mapped === DownloadStatus::Error) {
            $code = trim((string) ($status['errorCode'] ?? ''));
            $message = trim((string) ($status['errorMessage'] ?? ''));
            $errorMessage = trim("{$code} {$message}") !== ''
                ? trim("{$code} {$message}")
                : 'aria2 reported an error for this download.';
        }

        $updates = [
            'status' => $mapped,
            'total_bytes' => $total > 0 ? $total : $download->total_bytes,
            'downloaded_bytes' => $downloaded,
            'download_speed' => $mapped === DownloadStatus::Downloading ? $speed : 0,
            'upload_speed' => (int) ($status['uploadSpeed'] ?? 0),
            'progress' => $progress,
            'peers' => (int) ($status['numPeers'] ?? $status['connections'] ?? 0),
            'seeders' => (int) ($status['numSeeders'] ?? 0),
            'eta_seconds' => $eta,
            'error_message' => $errorMessage,
            'completed_at' => $mapped === DownloadStatus::Completed
                ? ($download->completed_at ?? now())
                : $download->completed_at,
        ];

        $torrentName = trim((string) ($btInfo['name'] ?? ''));
        if ($torrentName !== '') {
            $updates['name'] = $torrentName;
        }

        if (is_string($status['dir'] ?? null) && trim($status['dir']) !== '') {
            $updates['save_path'] = $status['dir'];
        }

        $download->forceFill($updates)->save();

        if ($files !== []) {
            $this->syncFiles($download->refresh(), $files, (string) ($status['dir'] ?? $download->save_path));
        }
    }

    private function syncFiles(Download $download, array $files, string $dir): void
    {
        $dir = rtrim($dir, DIRECTORY_SEPARATOR);
        $seenPaths = [];

        foreach ($files as $file) {
            if (! is_array($file)) {
                continue;
            }

            $absolutePath = (string) ($file['path'] ?? '');
            if ($absolutePath === '') {
                continue;
            }

            $relative = str_starts_with($absolutePath, $dir)
                ? ltrim(substr($absolutePath, strlen($dir)), DIRECTORY_SEPARATOR)
                : basename($absolutePath);

            if ($relative === '') {
                continue;
            }

            $seenPaths[] = $relative;

            DownloadFile::query()->updateOrCreate(
                [
                    'download_id' => $download->id,
                    'path' => $relative,
                ],
                [
                    'name' => basename($relative),
                    'size' => (int) ($file['length'] ?? 0),
                    'completed_bytes' => (int) ($file['completedLength'] ?? 0),
                    // aria2 returns the strings "true"/"false" — (bool)"false" would be true!
                    'selected' => filter_var($file['selected'] ?? true, FILTER_VALIDATE_BOOLEAN),
                ]
            );
        }

        if ($seenPaths !== []) {
            $download->files()
                ->whereNotIn('path', array_unique($seenPaths))
                ->delete();
        }
    }

    private function deleteDirectoryIfInsideDownloadPath(string $path): void
    {
        $basePath = realpath(rtrim($this->engine->downloadPath(), DIRECTORY_SEPARATOR));
        $realPath = realpath($path);

        if ($basePath === false || $realPath === false) {
            return;
        }

        // Never delete the downloads root itself or anything outside it.
        if ($realPath === $basePath || ! str_starts_with($realPath, $basePath.DIRECTORY_SEPARATOR)) {
            Log::warning('Refusing to delete path outside download directory: '.$realPath);

            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($realPath, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            $item->isDir() && ! $item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($realPath);
    }
}
