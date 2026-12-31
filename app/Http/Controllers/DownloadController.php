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
        $download = $service->createFromMagnet((string) $request->validated()['magnet']);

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
            ->with('success', 'Magnet added — downloading now.');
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
        if ($download->status->isActive() || $download->status === DownloadStatus::Completed) {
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

        $response = response()->file($path, [
            'Content-Type' => $this->mimeType($path),
            'Content-Disposition' => ($inline ? 'inline' : 'attachment')
                .'; filename="'.str_replace('"', '', $file->name).'"',
        ]);

        // Let Symfony/Apache-style range handling do its thing for
        // resume + seeking, and tell caches this is a big static file.
        $response->setAutoEtag();
        $response->headers->set('Accept-Ranges', 'bytes');
        $response->headers->set('Cache-Control', 'private, max-age=0');

        return $response;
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
