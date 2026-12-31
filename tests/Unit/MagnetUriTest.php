<?php

namespace Tests\Unit;

use App\Support\InvalidMagnetException;
use App\Support\MagnetUri;
use PHPUnit\Framework\TestCase;

class MagnetUriTest extends TestCase
{
    public function test_parses_hex_info_hash_name_and_multiple_trackers(): void
    {
        $parsed = MagnetUri::parse(
            'magnet:?xt=urn:btih:AaF4C61DDcc5e8a2dabede0f3b482cd9aea9434d'
            .'&dn=Big%20Buck%20Bunny'
            .'&tr=udp%3A%2F%2Ftracker.one%3A1337%2Fannounce'
            .'&tr=udp%3A%2F%2Ftracker.two%3A6969%2Fannounce'
            .'&xl=123456789'
        );

        $this->assertSame('aaf4c61ddcc5e8a2dabede0f3b482cd9aea9434d', $parsed['info_hash']);
        $this->assertSame('Big Buck Bunny', $parsed['name']);
        $this->assertSame(123456789, $parsed['exact_length']);
        $this->assertFalse($parsed['is_v2']);
        $this->assertSame([
            'udp://tracker.one:1337/announce',
            'udp://tracker.two:6969/announce',
        ], $parsed['trackers']);
    }

    public function test_parses_base32_info_hash(): void
    {
        // base32 form of aaf4c61ddcc5e8a2dabede0f3b482cd9aea9434d
        $parsed = MagnetUri::parse('magnet:?xt=urn:btih:VL2MMHO4YXUKFWV63YHTWSBM3GXKSQ2N');

        $this->assertSame('aaf4c61ddcc5e8a2dabede0f3b482cd9aea9434d', $parsed['info_hash']);
        $this->assertNull($parsed['name']);
        $this->assertSame([], $parsed['trackers']);
    }

    public function test_parses_v2_hash(): void
    {
        $hash = str_repeat('ab', 32);
        $parsed = MagnetUri::parse('magnet:?xt=urn:btmh:'.$hash);

        $this->assertSame($hash, $parsed['info_hash']);
        $this->assertTrue($parsed['is_v2']);
    }

    public function test_extracts_magnet_from_pasted_text(): void
    {
        $parsed = MagnetUri::parse(
            "copy this please\nmagnet:?xt=urn:btih:aaf4c61ddcc5e8a2dabede0f3b482cd9aea9434d&dn=X\nthanks"
        );

        $this->assertSame('X', $parsed['name']);
    }

    public function test_rejects_garbage(): void
    {
        $this->expectException(InvalidMagnetException::class);
        MagnetUri::parse('https://example.com/file.torrent');
    }

    public function test_rejects_bad_hash(): void
    {
        $this->expectException(InvalidMagnetException::class);
        MagnetUri::parse('magnet:?xt=urn:btih:not-a-hash!');
    }

    public function test_with_trackers_appends_only_missing(): void
    {
        $magnet = 'magnet:?xt=urn:btih:aaf4c61ddcc5e8a2dabede0f3b482cd9aea9434d&tr='.urlencode('udp://a.test/announce');

        $result = MagnetUri::withTrackers($magnet, ['udp://a.test/announce', 'udp://b.test/announce']);

        $this->assertStringContainsString('tr='.urlencode('udp://b.test/announce'), $result);
        $this->assertSame(2, substr_count($result, 'tr='));
    }
}
