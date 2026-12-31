<?php

namespace App\Services\Aria2;

use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

/**
 * Talks to a local aria2c daemon over JSON-RPC and (if needed) starts it.
 *
 * aria2 is the actual download engine: it handles BitTorrent magnet
 * metadata, DHT, peer exchange and trackers, opens up to 16 parallel
 * connections, splits files into pieces fetched at the same time and
 * writes straight to disk. PHP only orchestrates and serves files —
 * so a 50 GB torrent is no different from a 50 MB one from PHP's point
 * of view (no time limits, no memory limits, resumable).
 */
class Aria2Engine
{
    private string $rpcUrl;

    public function __construct()
    {
        $host = (string) config('magnet.rpc_host', '127.0.0.1');
        $port = (int) config('magnet.rpc_port', 6800);
        $this->rpcUrl = "http://{$host}:{$port}/jsonrpc";
    }

    // -- Binary discovery ---------------------------------------------------

    public function binaryPath(): ?string
    {
        $isWindows = DIRECTORY_SEPARATOR === '\\';

        $configured = config('magnet.binary');
        if (is_string($configured) && trim($configured) !== '') {
            $configured = trim($configured);

            if ($this->isBinaryFile($configured)) {
                return $configured;
            }

            // Wrong/stale path in .env — fall through to auto-detection
            // instead of failing every download.
        }

        $exe = $isWindows ? 'aria2c.exe' : 'aria2c';

        $candidates = [
            '/usr/bin/aria2c',
            '/usr/local/bin/aria2c',
            '/opt/homebrew/bin/aria2c',
            '/usr/local/opt/aria2/bin/aria2c',
            // Common Windows install locations (Chocolatey, Scoop, manual, winget)
            'C:/ProgramData/chocolatey/bin/'.$exe,
            (getenv('USERPROFILE') ?: 'C:/Users').'/scoop/apps/aria2/current/'.$exe,
            (getenv('ProgramFiles') ?: 'C:/Program Files').'/aria2/'.$exe,
        ];

        foreach ($candidates as $candidate) {
            if ($this->isBinaryFile($candidate)) {
                return $candidate;
            }
        }

        // PATH lookup: `where` on Windows, `which` everywhere else.
        $lookup = new Process($isWindows ? ['where', 'aria2c'] : ['which', 'aria2c']);
        $lookup->run();
        $path = strtok(trim($lookup->getOutput()), "\r\n"); // `where` can list several matches

        return ($lookup->isSuccessful() && is_string($path) && $path !== '' && $this->isBinaryFile($path))
            ? $path
            : null;
    }

    private function isBinaryFile(string $path): bool
    {
        if (! is_file($path)) {
            return false;
        }

        // is_executable() is unreliable for .exe files on Windows.
        if (DIRECTORY_SEPARATOR === '\\') {
            return str_ends_with(strtolower($path), '.exe') || is_executable($path);
        }

        return is_executable($path);
    }

    public function isInstalled(): bool
    {
        return $this->binaryPath() !== null;
    }

    public function installHint(): string
    {
        return 'The aria2 download engine is not installed. Install it with '
            .'“sudo apt install aria2” (Debian/Ubuntu), “brew install aria2” (macOS), '
            .'“winget install aria2.aria2” / “choco install aria2” (Windows), '
            .'or run the app with Docker: “docker compose up”. '
            .'If aria2 is installed but not detected, set MAGNET_ARIA2_BINARY to its full path in .env.';
    }

    // -- Daemon lifecycle ---------------------------------------------------

    public function isRunning(): bool
    {
        try {
            $this->rpc('aria2.getVersion', [], timeout: 2);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Make sure the aria2 RPC daemon is up, starting it if necessary.
     *
     * @throws EngineNotInstalledException
     * @throws Aria2RpcException
     */
    public function ensureRunning(): void
    {
        if ($this->isRunning()) {
            return;
        }

        $binary = $this->binaryPath();
        if ($binary === null) {
            throw new EngineNotInstalledException($this->installHint());
        }

        $downloadPath = $this->downloadPath();
        @mkdir($downloadPath, 0775, true);
        @mkdir(storage_path('logs'), 0775, true);

        $sessionDir = storage_path('app/aria2');
        @mkdir($sessionDir, 0775, true);
        $sessionFile = $sessionDir.'/session.txt';

        $isWindows = DIRECTORY_SEPARATOR === '\\';

        // aria2 has NO --rpc-listen-address option (passing one makes it
        // exit with "unrecognized option"). By default its RPC server
        // listens on loopback only; --rpc-listen-all=true exposes it on
        // all interfaces — only do that for a non-loopback rpc_host.
        $rpcHost = strtolower((string) config('magnet.rpc_host', '127.0.0.1'));
        $listenAll = ! in_array($rpcHost, ['', '127.0.0.1', 'localhost', '::1'], true);

        $args = [
            $binary,
            '--enable-rpc',
            '--rpc-listen-all='.($listenAll ? 'true' : 'false'),
            '--rpc-listen-port='.(string) config('magnet.rpc_port', 6800),
            // Windows aria2 has no daemon mode (it exits immediately);
            // there we spawn it in the foreground and poll RPC below.
            ...($isWindows ? [] : ['--daemon=true']),
            '--dir='.$downloadPath,
            '--log='.storage_path('logs/aria2.log'),
            '--log-level=warn',
            '--enable-dht=true',
            '--enable-peer-exchange=true',
            '--dht-listen-port=6881',
            '--listen-port=6881',
            '--bt-max-peers=200',
            '--max-concurrent-downloads='.(int) config('magnet.max_concurrent_downloads', 3),
            '--max-connection-per-server='.(int) config('magnet.connections_per_server', 16),
            '--split='.(int) config('magnet.split', 16),
            '--min-split-size=1M',
            '--continue=true',
            '--auto-save-interval=60',
            '--save-session='.$sessionFile,
            '--save-session-interval=60',
            '--file-allocation=none',
            '--seed-time='.(int) config('magnet.seed_time', 0),
            '--seed-ratio='.(string) config('magnet.seed_ratio', 0),
            '--bt-save-metadata=true',
            '--check-certificate=false',
        ];

        if ((int) config('magnet.max_download_limit', 0) > 0) {
            $args[] = '--max-overall-download-limit='.(int) config('magnet.max_download_limit');
        }
        if ((int) config('magnet.max_upload_limit', 0) > 0) {
            $args[] = '--max-overall-upload-limit='.(int) config('magnet.max_upload_limit');
        }

        $secret = config('magnet.rpc_secret');
        if (is_string($secret) && $secret !== '') {
            $args[] = '--rpc-secret='.$secret;
        }

        // Resume anything that was downloading before a restart.
        if (is_file($sessionFile) && filesize($sessionFile) > 0) {
            $args[] = '--input-file='.$sessionFile;
        }

        // Start the daemon without blocking on it:
        // - Unix: --daemon=true forks, the parent exits right away.
        // - Windows: no daemon mode, aria2c stays in the foreground.
        // Either way we poll the RPC port until it answers (usually <1s).
        // Another concurrent request may already have started aria2 —
        // then our instance fails to bind the port but RPC answers anyway.
        $process = new Process($args, base_path(), null, null, 60);
        $this->daemonProcess = $process;

        try {
            $process->start();
        } catch (\Throwable $e) {
            throw new Aria2RpcException(
                'Could not start the aria2 engine ('.$binary.'): '.$e->getMessage()
                .' — see storage/logs/aria2.log.',
                previous: $e
            );
        }

        for ($i = 0; $i < 30; $i++) {
            if ($this->isRunning()) {
                return;
            }
            usleep(200_000);
        }

        $detail = trim($process->getErrorOutput());

        throw new Aria2RpcException(
            'The aria2 engine did not become ready in time. See storage/logs/aria2.log.'
            .($detail !== '' ? ' aria2 said: '.$detail : '')
        );
    }

    public function version(): ?array
    {
        try {
            $result = $this->rpc('aria2.getVersion', [], timeout: 2);

            return is_array($result) ? $result : null;
        } catch (\Throwable) {
            return null;
        }
    }

    // -- RPC calls ----------------------------------------------------------

    /**
     * Add a magnet URI and return its aria2 GID.
     */
    public function addMagnet(string $magnetUri, string $dir, bool $pauseAfterMetadata = false): string
    {
        $options = [
            'dir' => $dir,
            'continue' => 'true',
            'enable-dht' => 'true',
            'enable-peer-exchange' => 'true',
            'dht-listen-port' => '6881',
            'listen-port' => '6881',
            'bt-max-peers' => '200',
            'max-connection-per-server' => (string) (int) config('magnet.connections_per_server', 16),
            'split' => (string) (int) config('magnet.split', 16),
            'min-split-size' => '1M',
            'seed-time' => (string) (int) config('magnet.seed_time', 0),
            'seed-ratio' => (string) config('magnet.seed_ratio', 0),
            // Save "<infohash>.torrent" next to the files so the user
            // can download that .torrent and open it in their own
            // client (Neat/Transmission/qBittorrent...) on their device.
            'bt-save-metadata' => 'true',
            // Preview mode: pause the real download as soon as aria2
            // creates it from the magnet metadata, so no pieces are
            // downloaded on this server — only the metadata (~75 KB).
            'pause-metadata' => $pauseAfterMetadata ? 'true' : 'false',
            // file-allocation / auto-save-interval are global daemon
            // options (set at launch in ensureRunning), not per-download.
        ];

        if ((int) config('magnet.max_download_limit', 0) > 0) {
            $options['max-download-limit'] = (string) (int) config('magnet.max_download_limit');
        }
        if ((int) config('magnet.max_upload_limit', 0) > 0) {
            $options['max-upload-limit'] = (string) (int) config('magnet.max_upload_limit');
        }

        $gid = $this->rpc('aria2.addUri', [[$magnetUri], $options]);

        if (! is_string($gid) || $gid === '') {
            throw new Aria2RpcException('aria2 did not return a download ID for this magnet link.');
        }

        return $gid;
    }

    /**
     * Status for one GID, or null when aria2 no longer knows it
     * (e.g. after a daemon restart — the caller should re-add the magnet).
     */
    public function tellStatus(string $gid): ?array
    {
        $keys = [
            'gid', 'status', 'totalLength', 'completedLength',
            'downloadSpeed', 'uploadSpeed', 'connections',
            'numPeers', 'numSeeders', 'dir', 'files', 'infoHash',
            'errorCode', 'errorMessage', 'bittorrent',
            // Magnet flow: addUri creates a metadata-only GID first;
            // aria2 then starts a NEW GID for the real torrent. The
            // metadata GID carries 'followedBy' (new GID), the real
            // one carries 'following' (metadata GID).
            'followedBy', 'following',
        ];

        try {
            $result = $this->rpc('aria2.tellStatus', [$gid, $keys]);
        } catch (Aria2RpcException $e) {
            if (str_contains($e->getMessage(), 'not found') || str_contains($e->getMessage(), 'No such')) {
                return null;
            }

            throw $e;
        }

        return is_array($result) ? $result : null;
    }

    public function getFiles(string $gid): array
    {
        try {
            $result = $this->rpc('aria2.getFiles', [$gid]);
        } catch (Aria2RpcException) {
            return [];
        }

        return is_array($result) ? $result : [];
    }

    public function pause(string $gid): void
    {
        $this->rpc('aria2.pause', [$gid]);
    }

    public function resume(string $gid): void
    {
        $this->rpc('aria2.unpause', [$gid]);
    }

    public function remove(string $gid): void
    {
        try {
            $this->rpc('aria2.forceRemove', [$gid]);
        } catch (Aria2RpcException) {
            // Already gone — nothing to do.
        }

        // Also clear it from stopped/completed results so the session
        // file does not resurrect it on restart.
        try {
            $this->rpc('aria2.removeDownloadResult', [$gid]);
        } catch (Aria2RpcException) {
        }
    }

    /**
     * Clear a finished/stopped download result (e.g. aria2's temporary
     * magnet-metadata GID after we followed over to the real GID), so
     * it does not linger or get resurrected from the session file.
     */
    public function removeResult(string $gid): void
    {
        try {
            $this->rpc('aria2.removeDownloadResult', [$gid]);
        } catch (Aria2RpcException) {
            // Already gone — nothing to do.
        }
    }

    public function globalStat(): array
    {
        try {
            $result = $this->rpc('aria2.getGlobalStat', [], timeout: 3);

            return is_array($result) ? $result : [];
        } catch (\Throwable) {
            return [];
        }
    }

    public function downloadPath(): string
    {
        $configured = config('magnet.download_path');

        return is_string($configured) && trim($configured) !== ''
            ? trim($configured)
            : storage_path('app/downloads');
    }

    // -- Low-level RPC ------------------------------------------------------

    /**
     * @param  array<int, mixed>  $params
     */
    public function rpc(string $method, array $params = [], int $timeout = 10): mixed
    {
        $secret = config('magnet.rpc_secret');
        if (is_string($secret) && $secret !== '') {
            array_unshift($params, 'token:'.$secret);
        }

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->post($this->rpcUrl, [
                    'jsonrpc' => '2.0',
                    'id' => 'magnet-downloader-'.uniqid('', true),
                    'method' => $method,
                    'params' => $params,
                ]);
        } catch (\Throwable $e) {
            throw new Aria2RpcException('Could not reach the aria2 engine at '.$this->rpcUrl.' — '.$e->getMessage(), previous: $e);
        }

        $json = $response->json();

        if (! is_array($json)) {
            throw new Aria2RpcException('The aria2 engine returned an unreadable response (HTTP '.$response->status().').');
        }

        if (isset($json['error']) && is_array($json['error'])) {
            $message = (string) ($json['error']['message'] ?? 'aria2 error');
            $code = $json['error']['code'] ?? null;

            throw new Aria2RpcException(trim(($code !== null ? "aria2 error {$code}: " : '').$message));
        }

        return $json['result'] ?? null;
    }
}
