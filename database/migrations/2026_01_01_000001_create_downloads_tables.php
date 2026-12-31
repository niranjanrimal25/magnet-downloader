<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('downloads', function (Blueprint $table) {
            $table->id();
            $table->string('info_hash', 64)->unique();
            $table->text('magnet_uri');
            $table->string('name')->nullable();
            $table->string('status', 32)->default('queued')->index();
            $table->string('engine_gid', 32)->nullable()->index();
            // Directory (absolute) aria2 writes this torrent into.
            $table->string('save_path')->nullable();
            $table->unsignedBigInteger('total_bytes')->default(0);
            $table->unsignedBigInteger('downloaded_bytes')->default(0);
            $table->unsignedBigInteger('download_speed')->default(0); // bytes/sec
            $table->unsignedBigInteger('upload_speed')->default(0);   // bytes/sec
            $table->decimal('progress', 5, 2)->default(0);
            $table->unsignedInteger('peers')->default(0);
            $table->unsignedInteger('seeders')->default(0);
            $table->unsignedInteger('eta_seconds')->nullable();
            $table->text('error_message')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('download_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('download_id')->constrained()->cascadeOnDelete();
            // Path relative to the download's save_path — never trust an
            // absolute path coming back from the engine.
            // text, not string(255): deeply nested torrents can have long paths.
            $table->text('path');
            $table->string('name');
            $table->unsignedBigInteger('size')->default(0);
            $table->unsignedBigInteger('completed_bytes')->default(0);
            $table->boolean('selected')->default(true);
            $table->timestamps();

            $table->index(['download_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('download_files');
        Schema::dropIfExists('downloads');
    }
};
