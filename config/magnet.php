<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Download engine (aria2c)
    |--------------------------------------------------------------------------
    |
    | Magnet links are downloaded by the `aria2c` binary, not by PHP.
    | aria2 speaks BitTorrent (magnet metadata, DHT, peer exchange,
    | trackers), opens many parallel connections per file and writes
    | straight to disk. That is what makes multi-gigabyte downloads
    | fast and unaffected by PHP time/memory limits.
    |
    | Install it with:  apt install aria2   (Debian/Ubuntu)
    |                   brew install aria2  (macOS)
    | or use the bundled Docker setup (`docker compose up`).
    |
    */

    // Path to the aria2c binary. Empty = auto-detect (PATH, then common locations).
    'binary' => env('MAGNET_ARIA2_BINARY'),

    // Local JSON-RPC endpoint of the aria2 daemon (loopback only).
    'rpc_host' => env('MAGNET_ARIA2_RPC_HOST', '127.0.0.1'),
    'rpc_port' => (int) env('MAGNET_ARIA2_RPC_PORT', 6800),
    'rpc_secret' => env('MAGNET_ARIA2_SECRET'),

    // Directory completed/partial files are written to.
    // Empty = storage/app/downloads
    'download_path' => env('MAGNET_DOWNLOAD_PATH'),

    // App to open downloaded .torrent files in, when the app runs on
    // the same machine (localhost) — used by "Download in Neat on
    // this Mac". Empty = "Neat Download Manager" on macOS,
    // system default app (xdg-open) on Linux.
    'local_downloader_app' => env('MAGNET_LOCAL_DOWNLOADER_APP'),

    // Speed tuning -----------------------------------------------------------
    // How many torrents may download at the same time.
    'max_concurrent_downloads' => (int) env('MAGNET_MAX_CONCURRENT_DOWNLOADS', 3),

    // Parallel connections per server/peer group. Higher = faster,
    // especially on high-bandwidth links. 16 is a good default.
    'connections_per_server' => (int) env('MAGNET_CONNECTIONS_PER_SERVER', 16),

    // How many pieces a single file is split into (downloaded in parallel).
    'split' => (int) env('MAGNET_SPLIT', 16),

    // Overall speed cap in bytes/sec. 0 = unlimited (use your full bandwidth).
    'max_download_limit' => (int) env('MAGNET_MAX_DOWNLOAD_LIMIT', 0),
    'max_upload_limit' => (int) env('MAGNET_MAX_UPLOAD_LIMIT', 0),

    // Stop seeding as soon as the download finishes (0 = don't waste the
    // server's upload bandwidth / disk after completion).
    'seed_time' => (int) env('MAGNET_SEED_TIME', 0),
    'seed_ratio' => (float) env('MAGNET_SEED_RATIO', 0),

    /*
    | Extra public trackers appended to magnets that carry none (or few)
    | of their own. Trackers only help peers find each other — the actual
    | file data always comes peer-to-peer via DHT/PEX as well.
    */
    'default_trackers' => [
        'udp://tracker.opentrackr.org:1337/announce',
        'udp://open.stealth.si:80/announce',
        'udp://tracker.torrent.eu.org:451/announce',
        'udp://tracker.dler.org:6969/announce',
        'udp://open.tracker.cl:1337/announce',
        'udp://exodus.desync.com:6969/announce',
        'udp://tracker.filemail.com:6969/announce',
        'wss://tracker.openwebtorrent.com',
    ],
];
