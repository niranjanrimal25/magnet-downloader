<?php

namespace App\Enums;

enum DownloadStatus: string
{
    case Queued = 'queued';
    case FetchingMetadata = 'fetching_metadata';
    case Downloading = 'downloading';
    case Paused = 'paused';
    // Metadata fetched and file list/total known, but (in preview
    // mode) deliberately NOT downloaded on the server yet — the user
    // downloads it to their own device via browser/Neat/IDM.
    case Ready = 'ready';
    case Completed = 'completed';
    case Error = 'error';

    public function isActive(): bool
    {
        return in_array($this, [self::Queued, self::FetchingMetadata, self::Downloading], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Queued => 'Queued',
            self::FetchingMetadata => 'Fetching metadata',
            self::Downloading => 'Downloading',
            self::Paused => 'Paused',
            self::Ready => 'Ready to download',
            self::Completed => 'Completed',
            self::Error => 'Failed',
        };
    }

    /**
     * Map an aria2 status string onto our own status.
     */
    public static function fromAria2(string $status, bool $hasMetadata): self
    {
        return match ($status) {
            // A magnet's temporary [METADATA] GID also reports
            // "complete" when only the .torrent metadata arrived.
            // Without real metadata/content that is NOT completion.
            'complete' => $hasMetadata ? self::Completed : self::FetchingMetadata,
            'paused' => self::Paused,
            'error', 'removed' => self::Error,
            'waiting' => $hasMetadata ? self::Queued : self::FetchingMetadata,
            'active' => $hasMetadata ? self::Downloading : self::FetchingMetadata,
            default => $hasMetadata ? self::Downloading : self::FetchingMetadata,
        };
    }
}
