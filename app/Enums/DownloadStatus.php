<?php

namespace App\Enums;

enum DownloadStatus: string
{
    case Queued = 'queued';
    case FetchingMetadata = 'fetching_metadata';
    case Downloading = 'downloading';
    case Paused = 'paused';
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
            'complete' => self::Completed,
            'paused' => self::Paused,
            'error', 'removed' => self::Error,
            'waiting' => $hasMetadata ? self::Queued : self::FetchingMetadata,
            'active' => $hasMetadata ? self::Downloading : self::FetchingMetadata,
            default => $hasMetadata ? self::Downloading : self::FetchingMetadata,
        };
    }
}
