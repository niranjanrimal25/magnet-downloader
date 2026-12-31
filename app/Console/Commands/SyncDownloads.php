<?php

namespace App\Console\Commands;

use App\Services\DownloadService;
use Illuminate\Console\Command;

class SyncDownloads extends Command
{
    protected $signature = 'magnet:sync';

    protected $description = 'Sync all active downloads with the aria2 engine (progress, speeds, files)';

    public function handle(DownloadService $service): int
    {
        $count = $service->syncAllActive();

        $this->info("Synced {$count} active download(s).");

        return self::SUCCESS;
    }
}
