<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DownloadFile extends Model
{
    protected $fillable = [
        'download_id',
        'path',
        'name',
        'size',
        'completed_bytes',
        'selected',
    ];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'completed_bytes' => 'integer',
            'selected' => 'boolean',
        ];
    }

    public function download(): BelongsTo
    {
        return $this->belongsTo(Download::class);
    }

    public function isComplete(): bool
    {
        return $this->size > 0 && $this->completed_bytes >= $this->size;
    }

    /**
     * Absolute (soft-resolved) path on disk. The caller must still verify
     * it is inside the download directory — see DownloadService::resolveFilePath().
     */
    public function absolutePath(Download $download): string
    {
        $base = rtrim((string) $download->save_path, DIRECTORY_SEPARATOR);

        return $base.DIRECTORY_SEPARATOR.ltrim($this->path, DIRECTORY_SEPARATOR);
    }

    public function toArrayForDownload(Download $download): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'path' => $this->path,
            'size' => $this->size,
            'size_formatted' => Download::formatBytes($this->size),
            'completed_bytes' => $this->completed_bytes,
            'selected' => $this->selected,
            'is_complete' => $this->isComplete(),
            'download_url' => $download->isCompleted()
                ? route('downloads.files.download', [$download, $this])
                : null,
            'stream_url' => $download->isCompleted()
                ? route('downloads.files.download', [$download, $this]).'?inline=1'
                : null,
        ];
    }
}
