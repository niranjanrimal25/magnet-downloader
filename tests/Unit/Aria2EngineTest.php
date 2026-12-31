<?php

namespace Tests\Unit;

use App\Services\Aria2\Aria2Engine;
use Tests\TestCase;

class Aria2EngineTest extends TestCase
{
    public function test_configured_executable_binary_is_used(): void
    {
        $name = DIRECTORY_SEPARATOR === '\\' ? 'aria2c.exe' : 'aria2c';
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'magnet-test-'.uniqid().'-'.$name;
        file_put_contents($path, "#!/bin/sh\n");
        @chmod($path, 0755);

        try {
            config(['magnet.binary' => $path]);

            $this->assertSame($path, (new Aria2Engine())->binaryPath());
        } finally {
            @unlink($path);
        }
    }

    public function test_stale_configured_path_falls_back_to_detection(): void
    {
        $name = DIRECTORY_SEPARATOR === '\\' ? 'aria2c.exe' : 'aria2c';
        $stale = '/nonexistent-magnet-dir/'.$name;

        config(['magnet.binary' => $stale]);

        // Must NOT blindly trust the configured path: either detection
        // finds a real aria2 elsewhere, or it reports "not found".
        $this->assertNotSame($stale, (new Aria2Engine())->binaryPath());
    }
}
