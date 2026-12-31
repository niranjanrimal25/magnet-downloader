<?php

namespace Tests\Feature;

use App\Services\Aria2\Aria2Engine;
use App\Services\Aria2\Aria2RpcException;
use Illuminate\Support\Facades\Artisan;
use Mockery;
use Tests\TestCase;

class MagnetDoctorTest extends TestCase
{
    private string $downloadPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->downloadPath = storage_path('app/downloads');
        @mkdir($this->downloadPath, 0775, true);
    }

    public function test_doctor_succeeds_when_engine_is_running(): void
    {
        $engine = Mockery::mock(Aria2Engine::class);
        $engine->shouldReceive('binaryPath')->andReturn('/usr/bin/aria2c');
        $engine->shouldReceive('isRunning')->andReturnTrue();
        $engine->shouldReceive('downloadPath')->andReturn($this->downloadPath);
        $this->app->instance(Aria2Engine::class, $engine);

        $this->artisan('magnet:doctor')->assertExitCode(0);
        $this->assertStringContainsString('Everything looks ready', Artisan::output());
    }

    public function test_doctor_fails_cleanly_when_engine_will_not_start(): void
    {
        $engine = Mockery::mock(Aria2Engine::class);
        $engine->shouldReceive('binaryPath')->andReturn('/usr/bin/aria2c');
        // isRunning is consulted before and after the failed start attempt.
        $engine->shouldReceive('isRunning')->andReturnFalse();
        $engine->shouldReceive('ensureRunning')
            ->andThrow(new Aria2RpcException('engine did not become ready'));
        $engine->shouldReceive('downloadPath')->andReturn($this->downloadPath);
        $this->app->instance(Aria2Engine::class, $engine);

        $this->artisan('magnet:doctor')->assertExitCode(1);

        $output = Artisan::output();
        $this->assertStringContainsString('Could NOT start aria2', $output);
        $this->assertStringNotContainsString('Everything looks ready', $output);
    }
}
