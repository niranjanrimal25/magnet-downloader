<?php

namespace App\Jobs;

use App\Models\Download;
use App\Services\DownloadService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class StartDownloadJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function backoff(): array
    {
        return [10, 30];
    }

    public function __construct(public int $downloadId)
    {
        // Default queue, so a plain `php artisan queue:work` picks it up.
    }

    public function handle(DownloadService $service): void
    {
        $download = Download::query()->find($this->downloadId);

        if ($download !== null) {
            $service->start($download);
        }
    }
}
