<?php

namespace App\Http\Controllers;

use App\Enums\DownloadStatus;
use App\Http\Requests\StoreDownloadRequest;
use App\Jobs\StartDownloadJob;
use App\Models\Download;
use App\Models\DownloadFile;
use App\Services\DownloadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

class DownloadController extends Controller
{
    public function index(DownloadService $service): View
    {
        // Opportunistically refresh active downloads so the list is never
        // wildly stale, but never block the page (or crash it) if the
        // engine is down: try at most once a minute to autostart it.
        $health = $this->healthCached($service);

        if ($health['running'] ?? false) {
            try {
                $service->syncAllActive();
            } catch (\Throwable) {
                // Dashboard still renders from the database.
            }
        }

        $downloads = Download::query()
            ->withCount('files')
            ->latest()
            ->paginate(20);

        return view('downloads.index', [
            'downloads' => $downloads,
            'health' => $health,
        ]);
    }

    public function store(StoreDownloadRequest $request, DownloadService $service): RedirectResponse
    {
        $previewOnly = $request->boolean('preview_only', false);

        $download = $service->createFromMagnet(
            (string) $request->validated()['magnet'],
            $previewOnly
        );

        if ($download->status === DownloadStatus::Queued) {
            // Engine was busy/unreachable during the request — let a
            // queue worker (or the scheduler) pick it up.
            try {
                StartDownloadJob::dispatch($download->id);
            } catch (\Throwable) {
                // The magnet:sync scheduler will also start queued items.
            }
        }

        if ($download->status === DownloadStatus::Error) {
            return redirect()
                ->route('downloads.index')
                ->with('error', $download->error_message ?? 'This download could not be started.')
                ->with('highlight', $download->id);
        }

        return redirect()
            ->route('downloads.show', $download)
            ->with('success', $previewOnly
                ? 'Magnet added — fetching metadata only (preview).'
                : 'Magnet added — downloading on the server now. When it reaches 100%, press Download and the whole file comes down in your browser.');
    }

    public function show(Download $download, DownloadService $service): View
    {
        // Sync for every status except Error — including Completed, so a
        // download falsely marked complete during aria2's magnet
        // metadata phase self-heals (followedBy -> real GID) on page load.
        if ($download->status !== DownloadStatus::Error) {
            try {
                $service->sync($download);
            } catch (\Throwable) {
            }
        }

        $download->load('files');

        return view('downloads.show', [
            'download' => $download,
            'health' => $this->healthCached($service),
        ]);
    }

    /**
     * Polled by the front-end every 2 seconds. Syncs from the engine
     * first so progress/speeds are always current.
     */
    public function status(Download $download, DownloadService $service): JsonResponse
    {
        if ($download->status->isActive()
            || $download->status === DownloadStatus::Completed
            || $download->status === DownloadStatus::Ready) {
            try {
                $service->sync($download);
            } catch (\Throwable $e) {
                return response()->json([
                    ...$download->refresh()->load('files')->toStatusArray(),
                    'engine_error' => $e->getMessage(),
                ]);
            }
        }

        return response()->json(
            $download->refresh()->load('files')->toStatusArray()
        );
    }

    public function pause(Download $download, DownloadService $service): RedirectResponse
    {
        $service->pause($download);

        return back()->with('success', 'Download paused.');
    }

    public function resume(Download $download, DownloadService $service): RedirectResponse
    {
        $service->resume($download);

        return back()->with('success', 'Download resumed.');
    }

    public function retry(Download $download, DownloadService $service): RedirectResponse
    {
        $download->forceFill([
            'engine_gid' => null,
            'status' => DownloadStatus::Queued,
            'download_speed' => 0,
            'upload_speed' => 0,
            'eta_seconds' => null,
            'error_message' => null,
        ])->save();

        $service->start($download->refresh());

        return redirect()
            ->route('downloads.show', $download)
            ->with('success', 'Retrying download…');
    }

    public function destroy(Request $request, Download $download, DownloadService $service): RedirectResponse
    {
        // The delete form only sends this when its checkbox is ticked.
        $deleteFiles = $request->boolean('delete_files', false);
        $service->deleteDownload($download, $deleteFiles);

        return redirect()
            ->route('downloads.index')
            ->with('success', 'Download removed'.($deleteFiles ? ' and its files deleted.' : '. Files kept on disk.'));
    }

    /**
     * Download (or inline-stream) one completed file.
     *
     * BinaryFileResponse sends the file from disk in chunks and, via
     * Symfony, honours HTTP Range requests — so browsers can resume
     * interrupted downloads and video players can seek/stream, even
     * for files many GB large, with near-zero PHP memory usage.
     */
    public function downloadFile(
        Download $download,
        DownloadFile $file,
        Request $request,
        DownloadService $service,
    ): BinaryFileResponse|RedirectResponse {
        abort_unless($file->download_id === $download->id, 404);

        if (! $download->isCompleted()) {
            return redirect()
                ->route('downloads.show', $download)
                ->with('error', 'This file is not finished downloading yet.');
        }

        try {
            $path = $service->resolveFilePath($download, $file);
        } catch (\RuntimeException) {
            abort(404, 'File not found on disk.');
        }

        $inline = $request->boolean('inline');

        // This URL is a plain, direct file link: browsers download it
        // natively, and download managers (Neat Download Manager, IDM,
        // Free Download Manager...) can intercept it or take the copied
        // link and fetch it with multiple parallel connections.
        $response = response()->file($path, [
            'Content-Type' => $this->mimeType($path),
            'Content-Disposition' => $this->contentDisposition($file->name, $inline),
        ]);

        // Symfony's BinaryFileResponse honours Range requests (206 +
        // Content-Range) and HEAD, which is what makes resume and
        // multi-connection downloads in download managers work.
        // The ETag lets a manager/browser validate a resumed transfer.
        $response->setAutoEtag();
        $response->headers->set('Accept-Ranges', 'bytes');
        $response->headers->set('Cache-Control', 'private, max-age=0, must-revalidate');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    /**
     * Download the .torrent file aria2 saved from the magnet metadata.
     * Open it in any torrent client (Neat Download Manager,
     * Transmission, qBittorrent...) and THAT app downloads the torrent
     * directly on the user's device — nothing was downloaded here
     * beyond the metadata needed to build this file.
     */
    public function torrent(Download $download, DownloadService $service): BinaryFileResponse
    {
        $path = $service->torrentFilePath($download);

        abort_if($path === null, 404, 'Torrent metadata is not available yet — wait for fetching to finish.');

        $response = response()->file($path, [
            'Content-Type' => 'application/x-bittorrent',
            'Content-Disposition' => $this->contentDisposition($download->display_name.'.torrent', false),
        ]);

        $response->setAutoEtag();
        $response->headers->set('Accept-Ranges', 'bytes');

        return $response;
    }

    /**
     * Open the .torrent file in a downloader app on THIS machine
     * (e.g. Neat Download Manager on macOS), which then downloads
     * the whole torrent on the user's device — one click, no manual
     * file opening. Localhost only: a remote server must never launch
     * apps, and `open`/`xdg-open` would act on the wrong machine.
     */
    public function openInApp(Request $request, Download $download, DownloadService $service): RedirectResponse
    {
        $ip = (string) $request->ip();
        abort_unless(
            $ip === '127.0.0.1' || $ip === '::1' || str_starts_with($ip, '127.'),
            403,
            'Opening a local downloader app only works when you run this app on your own computer (localhost). '
            .'Download the .torrent file instead and open it in your downloader.'
        );

        try {
            $service->openTorrentInLocalApp($download);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        $app = trim((string) config('magnet.local_downloader_app', ''))
            ?: (PHP_OS_FAMILY === 'Darwin' ? 'Neat Download Manager' : 'your downloader');

        return back()->with('success', "Opened in {$app} — downloading the full file there now.");
    }

    /**
     * RFC 5987 disposition: ASCII filename fallback for older clients
     * plus filename* (UTF-8) so brackets/spaces/non-ASCII names survive
     * intact in browsers and download managers.
     */
    private function contentDisposition(string $filename, bool $inline): string
    {
        $type = $inline ? 'inline' : 'attachment';

        $ascii = preg_replace('/[^\x20-\x7E]+/', '_', $filename) ?? $filename;
        $ascii = str_replace(['"', '\\', '/'], '_', $ascii);
        if (trim($ascii) === '') {
            $ascii = 'download';
        }

        return $type.'; filename="'.$ascii.'"; filename*=UTF-8\'\''.rawurlencode($filename);
    }

    private function mimeType(string $path): string
    {
        $mime = mime_content_type($path);

        return is_string($mime) && $mime !== '' ? $mime : 'application/octet-stream';
    }

    /**
     * Engine health is probed at most once per 30s so a missing aria2
     * binary doesn't slow every page load down.
     */
    private function healthCached(DownloadService $service): array
    {
        try {
            return Cache::remember('magnet.health', 30, function () use ($service) {
                $health = $service->engineHealth();

                if (($health['installed'] ?? false) && ! ($health['running'] ?? false)) {
                    // Best-effort autostart; failures surface as a banner.
                    try {
                        app(\App\Services\Aria2\Aria2Engine::class)->ensureRunning();
                        $health = $service->engineHealth();
                    } catch (\Throwable $e) {
                        $health['start_error'] = $e->getMessage();
                    }
                }

                return $health;
            });
        } catch (\Throwable) {
            return ['installed' => false, 'running' => false, 'hint' => null];
        }
    }
}
