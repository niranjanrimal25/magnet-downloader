<?php

use App\Http\Controllers\DownloadController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/downloads')->name('home');

Route::get('/downloads', [DownloadController::class, 'index'])->name('downloads.index');
Route::post('/downloads', [DownloadController::class, 'store'])->name('downloads.store');

Route::get('/downloads/{download}', [DownloadController::class, 'show'])->name('downloads.show');
Route::get('/downloads/{download}/status', [DownloadController::class, 'status'])->name('downloads.status');
Route::get('/downloads/{download}/torrent', [DownloadController::class, 'torrent'])->name('downloads.torrent');
Route::post('/downloads/{download}/open-in-app', [DownloadController::class, 'openInApp'])->name('downloads.open-in-app');

Route::post('/downloads/{download}/pause', [DownloadController::class, 'pause'])->name('downloads.pause');
Route::post('/downloads/{download}/resume', [DownloadController::class, 'resume'])->name('downloads.resume');
Route::post('/downloads/{download}/retry', [DownloadController::class, 'retry'])->name('downloads.retry');
Route::delete('/downloads/{download}', [DownloadController::class, 'destroy'])->name('downloads.destroy');

Route::get('/downloads/{download}/files/{file}/download', [DownloadController::class, 'downloadFile'])
    ->name('downloads.files.download');
