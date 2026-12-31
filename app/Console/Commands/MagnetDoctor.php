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
        $this->line('RPC running:  '.($engine->isRunning() ? 'yes' : 'no (will be started automatically on first download)'));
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

        $this->info('Everything looks ready. Paste a magnet link on the home page!');

        return self::SUCCESS;
    }
}
