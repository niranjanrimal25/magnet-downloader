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
            ->with(Mockery::type('string'), Mockery::type('string'))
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
}
