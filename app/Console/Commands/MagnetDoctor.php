<?php

namespace App\Console\Commands;

use App\Services\Aria2\Aria2Engine;
use Illuminate\Console\Command;

class MagnetDoctor extends Command
{
    protected $signature = 'magnet:doctor';

    protected $description = 'Check the download engine, download directory and disk space';

    public function handle(Aria2Engine $engine): int
    {
        $binary = $engine->binaryPath();
        $downloadPath = $engine->downloadPath();

        $this->line('PHP:          '.PHP_VERSION);
        $this->line('aria2c:       '.($binary ?? 'NOT FOUND'));
        $this->line('RPC endpoint: http://'.config('magnet.rpc_host').':'.config('magnet.rpc_port').'/jsonrpc');

        $startFailed = false;

        if ($binary !== null && ! $engine->isRunning()) {
            // Prove the engine can actually start (this is where Windows
            // PATH/permission problems show up) instead of just claiming
            // it will start on first download.
            $this->line('RPC running:  no — trying to start it now…');
            try {
                $engine->ensureRunning();
                $this->line('RPC running:  yes (started by magnet:doctor)');
            } catch (\Throwable $e) {
                $startFailed = true;
                $this->error('Could NOT start aria2: '.$e->getMessage());
                $this->error('Check storage/logs/aria2.log — common causes: an old aria2 process already holding port 6800/6881, or the binary path in .env is wrong.');
            }
        } else {
            $this->line('RPC running:  '.($engine->isRunning() ? 'yes' : 'no'));
        }
        $this->line('Downloads:    '.$downloadPath);

        if (! is_dir($downloadPath)) {
            try {
                mkdir($downloadPath, 0775, true);
                $this->line('Created download directory.');
            } catch (\Throwable $e) {
                $this->error('Could not create download directory: '.$e->getMessage());
            }
        }

        $this->line('Writable:     '.(is_writable($downloadPath) ? 'yes' : 'NO'));

        $free = @disk_free_space($downloadPath);
        if ($free !== false) {
            $this->line('Disk free:    '.\App\Models\Download::formatBytes((float) $free));
        }

        if ($binary === null) {
            $this->error($engine->installHint());

            return self::FAILURE;
        }

        if ($startFailed) {
            $this->error('aria2 is installed but would not start — fix the error above; downloads will stay Queued until it starts.');

            return self::FAILURE;
        }

        $this->info('Everything looks ready. Paste a magnet link on the home page!');

        return self::SUCCESS;
    }
}
