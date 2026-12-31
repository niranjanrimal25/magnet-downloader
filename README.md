# 🧲 Magnet Downloader (Laravel + aria2)

Paste a magnet link → the file downloads on your server as fast as the swarm allows →
download or stream it from your browser. **Any size**: 10 MB or 100 GB makes no difference
to PHP, because the actual downloading is done by a dedicated engine (`aria2c`) writing
straight to disk in the background.

## Quick start — Docker (recommended, everything included)

```bash
docker compose up --build
```

Open <http://localhost:8000>, paste a magnet link, hit **Download**.

Downloaded files persist in `./data/downloads`, the database in `./data/db`.
To stop: `docker compose down`.

## Quick start — manual (PHP + aria2 on your machine)

Requirements: PHP 8.3+, Composer, SQLite, and the **aria2** binary.

```bash
# 1. Install aria2 (the download engine)
sudo apt install aria2          # Debian / Ubuntu
brew install aria2              # macOS
# Windows: use the Docker quick start above

# 2. Install & configure the app
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate

# 3. (optional but recommended) check everything is wired up
php artisan magnet:doctor

# 4. Run it  ( terminal 1: web server · terminal 2: keep progress updated )
php artisan serve
php artisan schedule:work       # or run `php artisan magnet:sync` every minute via cron
```

Then open <http://localhost:8000>. You do **not** need a queue worker for normal use —
downloads start immediately in the request and are kept in sync by the scheduler
(and by the progress page itself while you watch it). A queue worker
(`php artisan queue:work`) is only used as a fallback retry path.

## How it works

```
Browser ──paste magnet──▶ Laravel ──JSON-RPC──▶ aria2c daemon ──BitTorrent──▶ peers
                            ▲                       │
                            └──── status/files ─────┘        writes files to
                            ▲                                storage/app/downloads/<hash>/
              progress polling (every 2s)
Browser ◀── streamed file (HTTP Range) ── Laravel ◀── disk
```

| Piece | File |
|---|---|
| Magnet parsing (v1 hex/base32, v2, `dn`, all `tr=` trackers, `xl`) | `app/Support/MagnetUri.php` |
| Download engine client + auto-starting the aria2 daemon | `app/Services/Aria2/Aria2Engine.php` |
| Orchestration: create / sync / pause / resume / delete / safe file paths | `app/Services/DownloadService.php` |
| Status syncing with aria2 (progress, speeds, peers, ETA, file list) | `DownloadService::sync()` + `magnet:sync` scheduler command |
| Web UI + JSON polling endpoint | `app/Http/Controllers/DownloadController.php`, `resources/views/downloads/` |

### Why is it fast / why can it handle any size?

* **aria2, not PHP**, fetches the torrent: DHT + peer exchange + trackers,
  up to **16 parallel connections**, files **split into 16 parallel pieces**,
  200 peers max. PHP time/memory limits never apply.
* Files are written **directly to disk** (`--file-allocation=none`, no preallocation stalls).
* No overall bandwidth cap by default (`MAGNET_MAX_DOWNLOAD_LIMIT=0`) — you get your full line speed.
* Serving a finished file uses Laravel's `BinaryFileResponse`: streamed from disk in
  chunks, with **HTTP Range** support — so browsers can resume a dropped download and
  video players can seek/stream instead of downloading the whole file first.
* Pausing, restarting the app, or restarting aria2 all resume from the partial files
  already on disk (aria2 `.aria2` control files + saved session).

Speed is ultimately capped by your connection **and by the swarm**: a torrent with
one slow seeder will be slow in any client. Popular torrents with many seeders will
saturate your line.

### Download the whole file in your browser (default), or preview first

A browser alone can't speak BitTorrent, so by default:

1. **Server downloads the torrent** — paste a magnet and aria2 fetches all
   pieces to this server's disk (16 parallel connections, resumable, any
   size). The page shows one total file — e.g. `movie.mkv · 1.9 GB` — with
   live progress.
2. **Browser downloads the whole file** — at 100% press
   **⬇ Download whole file in browser** and the finished file downloads
   straight to your device over HTTP (`Range`/`206` + ETag: resume and
   multi-connection supported, so Neat/IDM browser extensions can take
   over; or 🔗 Copy direct link and paste it into your manager).

Optional **preview mode** (tick “Preview only” when adding a magnet):
aria2 fetches only the `.torrent` metadata (~75 KB) and pauses
(`pause-metadata`), showing the file list + total size with status
**Ready to download** — nothing downloads on the server. From there:

- **⬇ Download whole file in browser** — resumes the server download, and
  the browser download of the finished file starts **automatically** at
  100% (one click total; a `localStorage` flag survives tab reloads).
- **Open in Neat on this Mac** (localhost only) — the local server hands
  the saved `<infohash>.torrent` to Neat directly (`open -a …` on macOS;
  app name via `MAGNET_LOCAL_DOWNLOADER_APP`) and Neat downloads the
  whole file. Note a `.torrent` file by itself is *not* the content,
  it's just metadata (names/sizes/piece hashes/trackers).
- **Open magnet link ↗ / ⬇ .torrent file only** — hand the magnet to your
  OS default torrent app (only works if an app registered the `magnet:`
  scheme — often nothing has on macOS, in which case the button falls
  back to downloading the `.torrent` file to open manually).

For multi-connection server pulls to run in parallel under the dev server,
start it with workers (macOS/Linux; the Docker image already does this):

```bash
PHP_CLI_SERVER_WORKERS=8 php artisan serve
```

(Without workers, `php -S` serves one connection at a time and a download
manager's parallel streams just queue. On Windows the built-in server is
single-threaded — use Docker for parallel pulls, or a real web server.)

### Useful commands

```bash
php artisan magnet:doctor   # engine installed? RPC up? disk free?
php artisan magnet:sync     # sync all active downloads with aria2 right now
php artisan test            # test suite (uses a fake engine — no aria2 needed)
```

## Configuration (`.env`)

| Variable | Default | Meaning |
|---|---|---|
| `MAGNET_ARIA2_BINARY` | auto-detect | Path to `aria2c` |
| `MAGNET_ARIA2_RPC_PORT` | `6800` | Local aria2 RPC port (loopback only) |
| `MAGNET_ARIA2_SECRET` | — | Optional RPC token |
| `MAGNET_DOWNLOAD_PATH` | `storage/app/downloads` | Where files are saved |
| `MAGNET_MAX_CONCURRENT_DOWNLOADS` | `3` | Torrents at once |
| `MAGNET_CONNECTIONS_PER_SERVER` | `16` | Parallel connections (speed!) |
| `MAGNET_SPLIT` | `16` | Parallel pieces per file (speed!) |
| `MAGNET_MAX_DOWNLOAD_LIMIT` | `0` | Bytes/sec cap, `0` = unlimited |
| `MAGNET_MAX_UPLOAD_LIMIT` | `0` | Bytes/sec cap, `0` = unlimited |
| `MAGNET_SEED_TIME` / `MAGNET_SEED_RATIO` | `0` / `0` | Stop seeding when done (saves your bandwidth) |

## Troubleshooting

* **“Engine not installed” banner** — install aria2 (above) or use Docker.
  Run `php artisan magnet:doctor` to see exactly what's missing.
  On Windows, reopen the terminal after installing so PATH refreshes; if it's
  still not detected, set `MAGNET_ARIA2_BINARY=` in `.env` to the full path
  (e.g. `C:/aria2/aria2c.exe`).
* **Stuck on “Queued” at 0% with “Engine stopped”** — aria2 is installed but
  failed to start. The page now shows the exact error; also run
  `php artisan magnet:doctor` (it tries to start aria2 and reports why not)
  and check `storage/logs/aria2.log`. Common causes: an old `aria2c` process
  already holding ports 6800/6881 (kill it in Task Manager / `pkill aria2c`),
  or the wrong binary path in `.env`. Fix the cause, then reopen the
  download page — a queued download retries automatically.
* **Stuck on “Fetching metadata”** — nobody is sharing that torrent's metadata yet,
  or your router/firewall blocks incoming peer connections. Open port **6881 (TCP+UDP)**
  on your router/server if you can; DHT usually still finds peers without it, just slower.
  Dead magnets (no seeders) will never start in any client.
* **Download page shows old progress** — run `php artisan schedule:work`, or just keep
  the download page open (it polls the engine every 2 seconds).
* **“No space left”** — check `df -h` / the free disk shown by `magnet:doctor`
  and delete finished downloads (the trash button also deletes their files).

## Notes & safety

* This is a single-user, local/LAN tool. It has **no login** — don't expose it to the
  public internet as-is. Put it behind a reverse proxy with auth, a VPN, or your LAN.
  The aria2 RPC port itself only listens on `127.0.0.1` and is never published by Docker.
* File serving verifies every path is inside the download directory before sending it.
* Only download content you have the right to download.

## Tests

```bash
php artisan test
```

Unit tests cover magnet parsing; feature tests run the whole flow
(add magnet → progress → complete → download/stream file) against a fake
aria2 engine, so no real torrent or `aria2c` binary is needed.
