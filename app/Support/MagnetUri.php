<?php

namespace App\Support;

/**
 * Parses a magnet URI into its useful parts.
 *
 * Handles BitTorrent v1 hashes (40-char hex and 32-char base32) and
 * v2 hashes (64-char hex / `btmh:`), the display name (`dn`), every
 * tracker (`tr`, repeated params are preserved), and exact length (`xl`).
 *
 * This class is intentionally framework-free so it can be unit-tested
 * and reused from anywhere.
 */
class MagnetUri
{
    /**
     * @return array{
     *     magnet_uri: string,
     *     info_hash: string,
     *     name: ?string,
     *     trackers: string[],
     *     exact_length: ?int,
     *     is_v2: bool
     * }
     */
    public static function parse(string $input): array
    {
        $magnet = self::extract($input);

        $query = substr($magnet, strpos($magnet, '?') + 1);
        $params = [];

        // NOTE: parse_str() would collapse repeated `tr=` params into one,
        // so the query is split manually.
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }

            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $params[urldecode($key)][] = urldecode($value);
        }

        $infoHash = null;
        $isV2 = false;

        foreach ($params['xt'] ?? [] as $xt) {
            if (preg_match('/^urn:btih:([a-zA-Z0-9]+)$/i', $xt, $m) === 1) {
                $infoHash = self::normalizeV1Hash($m[1]);
                $isV2 = false;
                break;
            }

            if (preg_match('/^urn:btmh:([a-zA-Z0-9]+)$/i', $xt, $m) === 1) {
                $infoHash = self::normalizeV2Hash($m[1]);
                $isV2 = true;
                break;
            }
        }

        if ($infoHash === null || $infoHash === '') {
            throw new InvalidMagnetException(
                'This magnet link has no valid BitTorrent info-hash (xt=urn:btih:...).'
            );
        }

        $name = isset($params['dn'][0]) && trim($params['dn'][0]) !== ''
            ? trim($params['dn'][0])
            : null;

        $trackers = array_values(array_unique(array_filter(
            array_map('trim', $params['tr'] ?? []),
            fn (string $t) => $t !== ''
        )));

        $exactLength = null;
        if (isset($params['xl'][0]) && is_numeric($params['xl'][0])) {
            $exactLength = (int) $params['xl'][0];
        }

        return [
            'magnet_uri' => $magnet,
            'info_hash' => $infoHash,
            'name' => $name,
            'trackers' => $trackers,
            'exact_length' => $exactLength,
            'is_v2' => $isV2,
        ];
    }

    /**
     * Accept a pasted blob that may contain a magnet link somewhere inside
     * it (extra whitespace, surrounding text copied from a web page, ...).
     */
    public static function extract(string $input): string
    {
        $input = trim($input);

        if (preg_match('/magnet:\?[^\s"\'<>]+/i', $input, $m) === 1) {
            return rtrim($m[0], " \t\r\n.,;");
        }

        throw new InvalidMagnetException('Please paste a valid magnet link (it starts with "magnet:?xt=...").');
    }

    public static function isValid(string $input): bool
    {
        try {
            self::parse($input);

            return true;
        } catch (InvalidMagnetException) {
            return false;
        }
    }

    /**
     * Append trackers that are not already present to a magnet URI.
     *
     * @param  string[]  $trackers
     */
    public static function withTrackers(string $magnetUri, array $trackers): string
    {
        $existing = [];
        if (preg_match_all('/[?&]tr=([^&]+)/', $magnetUri, $m) > 0) {
            $existing = array_map('urldecode', $m[1]);
        }

        $missing = array_values(array_diff($trackers, $existing));
        if ($missing === []) {
            return $magnetUri;
        }

        $extra = implode('', array_map(
            fn (string $t) => '&tr='.urlencode($t),
            $missing
        ));

        return $magnetUri.$extra;
    }

    private static function normalizeV1Hash(string $hash): string
    {
        $hash = trim($hash);

        // 40-char hex (SHA-1) — the common form.
        if (preg_match('/^[a-fA-F0-9]{40}$/', $hash) === 1) {
            return strtolower($hash);
        }

        // 32-char base32 encoding of the same 20 bytes.
        if (preg_match('/^[a-zA-Z2-7]{32}$/', $hash) === 1) {
            $decoded = self::base32Decode(strtoupper($hash));
            if ($decoded !== null && strlen($decoded) === 20) {
                return bin2hex($decoded);
            }
        }

        throw new InvalidMagnetException(
            'The info-hash in this magnet link is not a valid v1 hash (expected 40 hex or 32 base32 characters).'
        );
    }

    private static function normalizeV2Hash(string $hash): string
    {
        // v2 hashes may be hex (64 chars, SHA-256) or base32.
        if (preg_match('/^[a-fA-F0-9]{64}$/', $hash) === 1) {
            return strtolower($hash);
        }

        if (preg_match('/^[a-zA-Z2-7]{52}$/', $hash) === 1) {
            $decoded = self::base32Decode(strtoupper($hash));
            if ($decoded !== null && strlen($decoded) === 32) {
                return bin2hex($decoded);
            }
        }

        throw new InvalidMagnetException(
            'The info-hash in this magnet link is not a valid v2 hash (expected 64 hex characters).'
        );
    }

    private static function base32Decode(string $input): ?string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $buffer = 0;
        $bits = 0;
        $output = '';

        $length = strlen($input);
        for ($i = 0; $i < $length; $i++) {
            $value = strpos($alphabet, $input[$i]);
            if ($value === false) {
                return null;
            }

            $buffer = ($buffer << 5) | $value;
            $bits += 5;

            if ($bits >= 8) {
                $bits -= 8;
                $output .= chr(($buffer >> $bits) & 0xFF);
            }

            // Keep only the unconsumed low bits so the accumulator never
            // grows (and can never overflow a PHP integer).
            $buffer &= $bits > 0 ? ((1 << $bits) - 1) : 0;
        }

        return $output;
    }
}
