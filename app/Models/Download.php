<?php

namespace App\Models;

use App\Enums\DownloadStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Download extends Model
{
    protected $fillable = [
        'info_hash',
        'magnet_uri',
        'name',
        'status',
        'engine_gid',
        'save_path',
        'total_bytes',
        'downloaded_bytes',
        'download_speed',
        'upload_speed',
        'progress',
        'peers',
        'seeders',
        'eta_seconds',
        'error_message',
        'metadata',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => DownloadStatus::class,
            'total_bytes' => 'integer',
            'downloaded_bytes' => 'integer',
            'download_speed' => 'integer',
            'upload_speed' => 'integer',
            'progress' => 'float',
            'peers' => 'integer',
            'seeders' => 'integer',
            'eta_seconds' => 'integer',
            'metadata' => 'array',
            'completed_at' => 'datetime',
        ];
    }

    public function files(): HasMany
    {
        return $this->hasMany(DownloadFile::class)->orderBy('path');
    }

    public function isActive(): bool
    {
        return $this->status->isActive();
    }

    public function isCompleted(): bool
    {
        return $this->status === DownloadStatus::Completed;
    }

    /**
     * Human label: torrent name if we know it, otherwise a short hash.
     */
    public function getDisplayNameAttribute(): string
    {
        if (is_string($this->name) && trim($this->name) !== '') {
            return $this->name;
        }

        return 'Torrent '.substr($this->info_hash, 0, 8).'…';
    }

    public static function formatBytes(int|float $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' B';
        }

        $units = ['KB', 'MB', 'GB', 'TB', 'PB'];
        $value = (float) $bytes;
        $unit = 'B';

        foreach ($units as $unit) {
            $value /= 1024;
            if ($value < 1024) {
                break;
            }
        }

        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.').' '.$unit;
    }

    public static function formatDuration(?int $seconds): string
    {
        if ($seconds === null || $seconds <= 0) {
            return '—';
        }

        if ($seconds < 60) {
            return $seconds.'s';
        }

        if ($seconds < 3600) {
            return round($seconds / 60).'m';
        }

        if ($seconds < 86400) {
            return round($seconds / 3600, 1).'h';
        }

        return round($seconds / 86400, 1).'d';
    }

    /**
     * Serialisable shape used by the polling endpoint / front-end.
     */
    public function toStatusArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->display_name,
            'info_hash' => $this->info_hash,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'progress' => round((float) $this->progress, 2),
            'total_bytes' => $this->total_bytes,
            'downloaded_bytes' => $this->downloaded_bytes,
            'total_formatted' => self::formatBytes($this->total_bytes),
            'downloaded_formatted' => self::formatBytes($this->downloaded_bytes),
            'download_speed' => $this->download_speed,
            'download_speed_formatted' => self::formatBytes($this->download_speed).'/s',
            'upload_speed_formatted' => self::formatBytes($this->upload_speed).'/s',
            'peers' => $this->peers,
            'seeders' => $this->seeders,
            'eta_seconds' => $this->eta_seconds,
            'eta_formatted' => self::formatDuration($this->eta_seconds),
            'error_message' => $this->error_message,
            'completed_at' => $this->completed_at?->toIso8601String(),
            'torrent_url' => route('downloads.torrent', $this),
            'files' => $this->relationLoaded('files')
                ? $this->files->map(fn (DownloadFile $file) => $file->toArrayForDownload($this))->values()
                : [],
        ];
    }
}
