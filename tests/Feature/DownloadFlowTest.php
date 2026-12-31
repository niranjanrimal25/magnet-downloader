<?php

namespace Tests\Feature;

use App\Models\Download;
use App\Services\Aria2\Aria2Engine;
use App\Support\MagnetUri;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class DownloadFlowTest extends TestCase
{
    use RefreshDatabase;

    private const MAGNET = 'magnet:?xt=urn:btih:aaf4c61ddcc5e8a2dabede0f3b482cd9aea9434d&dn=Test%20File&tr=udp%3A%2F%2Ftracker.test%3A1337%2Fannounce';

    protected function setUp(): void
    {
        parent::setUp();

        config(['magnet.download_path' => storage_path('app/downloads')]);
    }

    /**
     * Bind a fake engine that behaves like a torrent with one
     * completed 2 KB file called hello.txt.
     */
    private function fakeEngine(): Mockery\MockInterface
    {
        $engine = Mockery::mock(Aria2Engine::class);

        $engine->shouldReceive('downloadPath')
            ->andReturn(storage_path('app/downloads'));
        $engine->shouldReceive('isInstalled')->andReturn(true);
        $engine->shouldReceive('isRunning')->andReturn(true);
        $engine->shouldReceive('binaryPath')->andReturn('/usr/bin/aria2c');
        $engine->shouldReceive('version')->andReturn(['version' => '1.37.0']);
        $engine->shouldReceive('globalStat')->andReturn([
            'downloadSpeed' => '0', 'uploadSpeed' => '0',
            'numActive' => '0', 'numWaiting' => '0', 'numStopped' => '1',
        ]);
        $engine->shouldReceive('ensureRunning')->andReturnTrue();
        $engine->shouldReceive('addMagnet')
            ->with(Mockery::type('string'), Mockery::type('string'), Mockery::any())
            ->andReturn('gid1234567890abcdef');
        $engine->shouldReceive('tellStatus')
            ->with('gid1234567890abcdef')
            ->andReturn([
                'gid' => 'gid1234567890abcdef',
                'status' => 'complete',
                'totalLength' => '2048',
                'completedLength' => '2048',
                'downloadSpeed' => '0',
                'uploadSpeed' => '0',
                'connections' => '0',
                'numPeers' => '0',
                'numSeeders' => '3',
                'dir' => storage_path('app/downloads/aaf4c61ddcc5e8a2dabede0f3b482cd9aea9434d'),
                'infoHash' => 'aaf4c61ddcc5e8a2dabede0f3b482cd9aea9434d',
                'bittorrent' => ['info' => ['name' => 'Test File', 'mode' => 'single']],
                'files' => [[
                    'index' => '1',
                    'path' => storage_path('app/downloads/aaf4c61ddcc5e8a2dabede0f3b482cd9aea9434d/hello.txt'),
                    'length' => '2048',
                    'completedLength' => '2048',
                    'selected' => 'true',
                ]],
            ]);
        $engine->shouldReceive('remove')->andReturnNull();
        $engine->shouldReceive('removeResult')->andReturnNull();
        $engine->shouldReceive('pause')->andReturnNull();
        $engine->shouldReceive('resume')->andReturnNull();

        $this->app->instance(Aria2Engine::class, $engine);

        return $engine;
    }

    public function test_home_redirects_to_downloads_and_page_renders(): void
    {
        $this->fakeEngine();

        $this->get('/')->assertRedirect('/downloads');
        $this->get('/downloads')->assertOk()->assertSee('Download from a magnet link');
    }

    public function test_adding_a_magnet_creates_a_completed_download_with_files(): void
    {
        $this->fakeEngine();

        // The file on disk the download endpoint will serve.
        $downloadDir = storage_path('app/downloads/'.MagnetUri::parse(self::MAGNET)['info_hash']);
        @mkdir($downloadDir, 0775, true);
        file_put_contents($downloadDir.'/hello.txt', str_repeat('hello magnet ', 160));

        $response = $this->post('/downloads', ['magnet' => self::MAGNET]);

        $download = Download::query()->first();
        $this->assertNotNull($download);
        $response->assertRedirect(route('downloads.show', $download));

        $this->assertSame('completed', $download->status->value);
        $this->assertSame(2048, $download->total_bytes);
        $this->assertSame(100.0, (float) $download->progress);
        $this->assertCount(1, $download->files);
        $this->assertSame('hello.txt', $download->files->first()->name);

        // JSON status endpoint agrees.
        $this->getJson(route('downloads.status', $download))
            ->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('progress', 100);

        // Completed page: one-click whole-file browser download.
        $this->get(route('downloads.show', $download))
            ->assertOk()
            ->assertSee('Download whole file in browser')
            ->assertSee('file-download-link');
    }

    public function test_duplicate_magnet_returns_existing_download(): void
    {
        $this->fakeEngine();

        $this->post('/downloads', ['magnet' => self::MAGNET]);
        $this->post('/downloads', ['magnet' => self::MAGNET]);

        $this->assertSame(1, Download::count());
    }

    public function test_invalid_magnet_is_rejected(): void
    {
        $this->fakeEngine();

        $this->post('/downloads', ['magnet' => 'not a magnet'])
            ->assertSessionHasErrors('magnet');

        $this->assertSame(0, Download::count());
    }

    public function test_completed_file_can_be_downloaded(): void
    {
        $this->fakeEngine();

        $downloadDir = storage_path('app/downloads/'.MagnetUri::parse(self::MAGNET)['info_hash']);
        @mkdir($downloadDir, 0775, true);
        $contents = str_repeat('hello magnet ', 160);
        file_put_contents($downloadDir.'/hello.txt', $contents);

        $this->post('/downloads', ['magnet' => self::MAGNET]);

        $download = Download::query()->first();
        $file = $download->files->first();

        $this->get(route('downloads.files.download', [$download, $file]))
            ->assertOk()
            ->assertDownload('hello.txt');

        $inline = $this->get(route('downloads.files.download', [$download, $file]).'?inline=1')
            ->assertOk();

        $this->assertStringContainsString(
            'inline',
            (string) $inline->headers->get('Content-Disposition')
        );
    }

    public function test_magnet_metadata_gid_hops_to_real_torrent_gid_and_pauses_for_preview(): void
    {
        // aria2 magnet flow: the first GID downloads only the .torrent
        // metadata (as a "[METADATA]..." pseudo-file) and reports
        // "complete"; the real torrent continues under a NEW GID,
        // linked via 'followedBy'. In preview mode (the default) the
        // real GID must then be PAUSED on the server — status "ready"
        // with the total file known (2147483648 bytes), never
        // "completed" at ~75 KB and never actually downloading here.
        $hash = MagnetUri::parse(self::MAGNET)['info_hash'];
        $dir = storage_path('app/downloads/'.$hash);
        $metadataGid = 'aaaa1111aaaa1111';
        $realGid = 'bbbb2222bbbb2222';

        $engine = Mockery::mock(Aria2Engine::class);
        $engine->shouldReceive('downloadPath')->andReturn(storage_path('app/downloads'));
        $engine->shouldReceive('isInstalled')->andReturn(true);
        $engine->shouldReceive('isRunning')->andReturn(true);
        $engine->shouldReceive('binaryPath')->andReturn('/usr/bin/aria2c');
        $engine->shouldReceive('version')->andReturn(['version' => '1.37.0']);
        $engine->shouldReceive('globalStat')->andReturn([]);
        $engine->shouldReceive('ensureRunning')->andReturnTrue();
        $engine->shouldReceive('addMagnet')
            ->with(Mockery::type('string'), Mockery::type('string'), true)
            ->andReturn($metadataGid);
        $engine->shouldReceive('removeResult')->with($metadataGid)->andReturnNull();
        $engine->shouldReceive('pause')->with($realGid)->andReturnNull();
        $engine->shouldReceive('tellStatus')
            ->with($metadataGid)
            ->andReturn([
                'gid' => $metadataGid,
                'status' => 'complete',
                'totalLength' => '74990',
                'completedLength' => '74990',
                'downloadSpeed' => '0',
                'uploadSpeed' => '0',
                'connections' => '0',
                'numPeers' => '0',
                'numSeeders' => '0',
                'dir' => $dir,
                'infoHash' => $hash,
                'followedBy' => $realGid,
                'bittorrent' => ['info' => []],
                'files' => [[
                    'index' => '1',
                    'path' => $dir.'/[METADATA]Test+File',
                    'length' => '74990',
                    'completedLength' => '74990',
                    'selected' => 'true',
                ]],
            ]);
        $realActive = [
            'gid' => $realGid,
            'status' => 'active',
            'totalLength' => '2147483648',
            'completedLength' => '0',
            'downloadSpeed' => '1048576',
            'uploadSpeed' => '0',
            'connections' => '5',
            'numPeers' => '7',
            'numSeeders' => '2',
            'dir' => $dir,
            'infoHash' => $hash,
            'following' => $metadataGid,
            'bittorrent' => ['info' => ['name' => 'Test File', 'mode' => 'single']],
            'files' => [[
                'index' => '1',
                'path' => $dir.'/movie.mkv',
                'length' => '2147483648',
                'completedLength' => '0',
                'selected' => 'true',
            ]],
        ];
        $realPaused = $realActive;
        $realPaused['status'] = 'paused';
        $realPaused['downloadSpeed'] = '0';
        // 1st call (hop): still running. 2nd call (after our preview
        // pause): paused — that is the status that must be applied.
        $engine->shouldReceive('tellStatus')
            ->with($realGid)
            ->andReturnValues([$realActive, $realPaused]);
        $this->app->instance(Aria2Engine::class, $engine);

        // Preview mode is now opt-in (checkbox): ask for it explicitly.
        $this->post('/downloads', ['magnet' => self::MAGNET, 'preview_only' => '1']);

        $download = Download::query()->first();
        $this->assertNotNull($download);
        $this->assertSame($realGid, $download->engine_gid);
        $this->assertSame('ready', $download->status->value);
        $this->assertSame(2147483648, $download->total_bytes);
        $this->assertSame(0, $download->downloaded_bytes);
        $this->assertSame(0.0, (float) $download->progress);
        $this->assertCount(1, $download->files);
        $this->assertSame('movie.mkv', $download->files->first()->name);

        // The Ready page offers the browser whole-file download first,
        // with Neat/.torrent as secondary options.
        $this->get(route('downloads.show', $download))
            ->assertOk()
            ->assertSee('Download whole file in browser')
            ->assertSee('browser-whole-download')
            ->assertSee('Download in Neat on this Mac')
            ->assertSee('magnet-handoff')
            ->assertSee('.torrent file');
    }

    public function test_file_endpoint_supports_range_requests_for_download_managers(): void
    {
        $this->fakeEngine();

        $downloadDir = storage_path('app/downloads/'.MagnetUri::parse(self::MAGNET)['info_hash']);
        @mkdir($downloadDir, 0775, true);
        $contents = str_repeat('hello magnet ', 160); // 2080 bytes
        file_put_contents($downloadDir.'/hello.txt', $contents);

        $this->post('/downloads', ['magnet' => self::MAGNET]);

        $download = Download::query()->first();
        $file = $download->files->first();
        $url = route('downloads.files.download', [$download, $file]);

        // Browser / Neat / IDM resume + multi-connection protocol.
        // (Assert headers/status: BinaryFileResponse bodies are not
        // exposed via getContent() in tests, but Symfony's prepare()
        // sets exactly these when honouring the Range request.)
        $range = $this->get($url, ['Range' => 'bytes=100-199'])
            ->assertStatus(206)
            ->assertHeader('Accept-Ranges', 'bytes')
            ->assertHeader('Content-Range', 'bytes 100-199/2080')
            ->assertHeader('Content-Length', '100');

        $this->assertNotEmpty($range->headers->get('ETag'));

        // HEAD (download managers probe with it) reports the full size.
        $this->head($url)
            ->assertOk()
            ->assertHeader('Content-Length', '2080')
            ->assertHeader('Accept-Ranges', 'bytes');
    }

    public function test_download_sets_attachment_disposition_with_utf8_filename(): void
    {
        $this->fakeEngine();

        $downloadDir = storage_path('app/downloads/'.MagnetUri::parse(self::MAGNET)['info_hash']);
        @mkdir($downloadDir, 0775, true);
        file_put_contents($downloadDir.'/hello.txt', str_repeat('hello magnet ', 160));

        $this->post('/downloads', ['magnet' => self::MAGNET]);

        $download = Download::query()->first();
        $file = $download->files->first();

        $response = $this->get(route('downloads.files.download', [$download, $file]))->assertOk();

        $disposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringStartsWith('attachment', $disposition);
        $this->assertStringContainsString('filename="hello.txt"', $disposition);
        $this->assertStringContainsString("filename*=UTF-8''hello.txt", $disposition);
    }

    public function test_torrent_file_can_be_downloaded_for_use_in_own_client(): void
    {
        $this->fakeEngine();

        $hash = MagnetUri::parse(self::MAGNET)['info_hash'];
        $downloadDir = storage_path('app/downloads/'.$hash);
        @mkdir($downloadDir, 0775, true);
        file_put_contents($downloadDir.'/hello.txt', str_repeat('hello magnet ', 160));
        // aria2 saves metadata as "<infohash>.torrent" in the dir.
        file_put_contents($downloadDir.'/'.$hash.'.torrent', 'd8:announce35:udp://tracker.test:1337/announce4:infodee');

        $this->post('/downloads', ['magnet' => self::MAGNET]);

        $download = Download::query()->first();

        $response = $this->get(route('downloads.torrent', $download))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/x-bittorrent');

        $disposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringStartsWith('attachment', $disposition);
        $this->assertStringContainsString('.torrent', $disposition);
    }

    public function test_open_in_app_is_allowed_from_localhost(): void
    {
        $download = Download::query()->create([
            'info_hash' => 'aaf4c61ddcc5e8a2dabede0f3b482cd9aea9434d',
            'magnet_uri' => self::MAGNET,
            'name' => 'Test File',
            'status' => 'ready',
            'save_path' => storage_path('app/downloads/aaf4c61ddcc5e8a2dabede0f3b482cd9aea9434d'),
            'total_bytes' => 2048,
        ]);

        $service = Mockery::mock(\App\Services\DownloadService::class);
        $service->shouldReceive('openTorrentInLocalApp')->once()->andReturnNull();
        $this->app->instance(\App\Services\DownloadService::class, $service);

        $this->from(route('downloads.show', $download))
            ->post(route('downloads.open-in-app', $download))
            ->assertRedirect(route('downloads.show', $download))
            ->assertSessionHas('success');
    }

    public function test_open_in_app_is_forbidden_for_remote_requests(): void
    {
        $download = Download::query()->create([
            'info_hash' => 'aaf4c61ddcc5e8a2dabede0f3b482cd9aea9434d',
            'magnet_uri' => self::MAGNET,
            'name' => 'Test File',
            'status' => 'ready',
            'save_path' => storage_path('app/downloads/aaf4c61ddcc5e8a2dabede0f3b482cd9aea9434d'),
            'total_bytes' => 2048,
        ]);

        $service = Mockery::mock(\App\Services\DownloadService::class);
        $service->shouldNotReceive('openTorrentInLocalApp');
        $this->app->instance(\App\Services\DownloadService::class, $service);

        $this->call('POST', route('downloads.open-in-app', $download), [], [], [], [
            'REMOTE_ADDR' => '203.0.113.10',
        ])->assertForbidden();
    }
}
