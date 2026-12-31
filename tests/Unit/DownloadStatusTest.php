<?php

namespace Tests\Unit;

use App\Enums\DownloadStatus;
use PHPUnit\Framework\TestCase;

class DownloadStatusTest extends TestCase
{
    public function test_complete_with_real_metadata_is_completed(): void
    {
        $this->assertSame(
            DownloadStatus::Completed,
            DownloadStatus::fromAria2('complete', true)
        );
    }

    public function test_complete_metadata_phase_is_not_completed(): void
    {
        // aria2's temporary [METADATA] magnet GID also reports
        // "complete" once the .torrent metadata arrives — that must
        // not be mistaken for the torrent itself being finished.
        $this->assertSame(
            DownloadStatus::FetchingMetadata,
            DownloadStatus::fromAria2('complete', false)
        );
    }

    public function test_ready_is_not_active_and_labelled_for_device_download(): void
    {
        $this->assertFalse(DownloadStatus::Ready->isActive());
        $this->assertSame('Ready to download', DownloadStatus::Ready->label());
        // aria2 still reports the paused-at-metadata torrent as
        // "paused"; the service maps preview-mode pauses to Ready.
        $this->assertSame(
            DownloadStatus::Paused,
            DownloadStatus::fromAria2('paused', true)
        );
    }

    public function test_active_without_metadata_is_fetching(): void
    {
        $this->assertSame(
            DownloadStatus::FetchingMetadata,
            DownloadStatus::fromAria2('active', false)
        );
        $this->assertSame(
            DownloadStatus::Downloading,
            DownloadStatus::fromAria2('active', true)
        );
    }
}
