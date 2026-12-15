<?php
/**
 * TTN QRZ XML lookup
 * LOCATION (proposed): portal/includes/enrich-qrz.php
 *
 * Verified live tonight (WebFetch, this session) against QRZ's own spec
 * at qrz.com/page/current_spec.html: this is the dynamic session-key
 * model, not the static Logbook API key product. Username+password log
 * in once, get a session key back, cache and reuse it until QRZ signals
 * it's invalid (spec: "clients should expect to perform only one login
 * operation per session," no guaranteed key lifetime, re-auth on demand).
 *
 * CREDENTIAL HANDLING -- the whole point of scaffolding this now: the
 * real QRZ username/password never passes through this chat or any
 * Claude session, in either direction. This file only ever READS them
 * from a config file that doesn't exist yet in this delivery. Until
 * Bobby drops real values into that file over SSH, every call below
 * just returns null -- the page degrades to "no QRZ data" instead of
 * erroring, same pattern as the other try/catch guards tonight.
 *
 * Expected config file (create on CT713, NOT in the git repo):
 *   /etc/ttn/qrz_credentials.ini
 *   [qrz]
 *   username = "W4BWW"
 *   password = "..."
 *
 * ASSUMPTION: exact ini path/section -- I made this up to match the
 * existing /etc/ttn/credentials.ini pattern (same directory, same ini
 * format) since I don't have a real convention to confirm it against.
 * Change the constant below if you want it elsewhere.
 */

define('TTN_QRZ_CRED_FILE', '/etc/ttn/qrz_credentials.ini');   // old location, still read as a fallback
// fix #9 (2026-12-15): out of /tmp, into a private dir owned by the web user.
define('TTN_QRZ_STATE_DIR', '/var/lib/ttn/qrz');                 // www-data, 0700
define('TTN_QRZ_SESSION_CACHE', TTN_QRZ_STATE_DIR . '/session.json');
define('TTN_QRZ_FAIL_MARK', TTN_QRZ_STATE_DIR . '/login_failed'); // v2: back off 15 min after a failed login

/** Write a QRZ state file 0600, owned like its directory (so a root CLI run can't lock out www-data). */
function ttn_qrz_state_write(string $path, string $data): void {
    if (!is_dir(TTN_QRZ_STATE_DIR) || !is_writable(TTN_QRZ_STATE_DIR)) {
        static $warned = false;
        if (!$warned) { error_log('[qrz] ' . TTN_QRZ_STATE_DIR . ' missing or not writable -- session not cached'); $warned = true; }
        return;
    }
    $tmp = $path . '.' . getmypid() . '.tmp';
    $old = umask(0077);
    $ok = @file_put_contents($tmp, $data) !== false;
    umask($old);
    if (!$ok) return;
    @chmod($tmp, 0600);
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $st = @stat(TTN_QRZ_STATE_DIR);
        if ($st) { @chown($tmp, $st['uid']); @chgrp($tmp, $st['gid']); }
    }
    @rename($tmp, $path);
}
define('TTN_QRZ_TTL_FOUND', 30 * 86400);
define('TTN_QRZ_TTL_MISSING', 7 * 86400);
define('TTN_QRZ_FETCH_PER_REQUEST', 5);                        // new QRZ lookups per page load, at most

/**
 * v2 (2026-12-14): local cache. Last Heard calls this, never QRZ directly.
 * Returns the cached record (or null) and asks QRZ only for callsigns that
 * aren't cached or are past their TTL, at most TTN_QRZ_FETCH_PER_REQUEST per
 * request. Anything not fetched this time is picked up by later page loads.
 * Needs table lh_qrz_cache (migrations/lh_qrz_cache.sql).
 */
function ttn_qrz_normalize(string $call): ?string {
    $c = strtoupper(trim($call));
    $c = preg_split('#[-/ ]#', $c)[0];          // W4BWW-L, W4BWW/M -> W4BWW
    return preg_match('/^(?=.*\d)[A-Z0-9]{3,7}$/', $c) && !ctype_digit($c) ? $c : null;
}

/** fix #10: one QRZ lookup into the cache, no per-request budget (cron only). */
function ttn_qrz_fetch_into_cache(string $call): ?array {
    $c = ttn_qrz_normalize($call);
    if ($c === null) return null;
    db_execute("DELETE FROM lh_qrz_cache WHERE callsign = ?", [$c]);   // force past the TTL check
    return ttn_qrz_cached($c, true, true);
}

function ttn_qrz_cached(string $call, bool $may_fetch = true, bool $no_budget = false): ?array {
    static $fetched = 0, $memo = [];
    $c = ttn_qrz_normalize($call);
    if ($c === null) {
        return null;
    }
    if (!$no_budget && array_key_exists($c, $memo)) {
        return $memo[$c];
    }
    try {
        $row = db_row("SELECT found, name, location, grid, UNIX_TIMESTAMP(fetched_at) AS t FROM lh_qrz_cache WHERE callsign = ?", [$c]);
    } catch (\Throwable $e) {
        return $memo[$c] = null;               // table not created yet
    }
    $fresh = $row && (time() - (int)$row['t']) < ($row['found'] ? TTN_QRZ_TTL_FOUND : TTN_QRZ_TTL_MISSING);
    if (!$fresh && $may_fetch && ($no_budget || $fetched < TTN_QRZ_FETCH_PER_REQUEST) && ttn_qrz_session_ok()
        && ttn_qrz_credentials()[0]) {
        $fetched++;
        $GLOBALS['ttn_qrz_error'] = false;
        $q = ttn_qrz_lookup($c);
        if ($q !== null || empty($GLOBALS['ttn_qrz_error'])) {   // cache "not found" only when QRZ really answered
            db_execute("REPLACE INTO lh_qrz_cache (callsign, found, name, location, grid, fetched_at) VALUES (?,?,?,?,?,NOW())",
                [$c, $q ? 1 : 0, $q['name'] ?? null, isset($q['location']) ? trim($q['location'], ' ,') : null, $q['grid'] ?? null]);
            $row = ['found' => $q ? 1 : 0, 'name' => $q['name'] ?? null,
                    'location' => isset($q['location']) ? trim($q['location'], ' ,') : null, 'grid' => $q['grid'] ?? null];
        }
    }
    if (!$row || !$row['found']) {
        return $memo[$c] = null;
    }
    return $memo[$c] = ['name' => $row['name'] ?: null, 'location' => $row['location'] ?: null, 'grid' => $row['grid'] ?: null];
}

/** false for 15 minutes after a failed QRZ login, so a bad password can't hammer QRZ. */
function ttn_qrz_session_ok(): bool {
    return !(file_exists(TTN_QRZ_FAIL_MARK) && time() - filemtime(TTN_QRZ_FAIL_MARK) < 900);
}

/** v2: credentials from the admin API Credentials page (/etc/ttn/credentials.ini [qrz]), old file as fallback. */
function ttn_qrz_credentials(): array {
    if (!function_exists('ttn_credentials_read_section') && defined('TTN_INCLUDES') && file_exists(TTN_INCLUDES . '/credentials-ini.php')) {
        require_once TTN_INCLUDES . '/credentials-ini.php';
    }
    $c = function_exists('ttn_credentials_read_section') ? ttn_credentials_read_section('qrz') : [];
    if (empty($c['username']) && file_exists(TTN_QRZ_CRED_FILE)) {
        $old = @parse_ini_file(TTN_QRZ_CRED_FILE, true);
        $c = $old['qrz'] ?? [];
    }
    return [$c['username'] ?? null, $c['password'] ?? null];
}

function ttn_qrz_lookup(string $callsign): ?array {
    $session_key = ttn_qrz_get_session_key();
    if (!$session_key) {
        $GLOBALS['ttn_qrz_error'] = true;
        return null; // no credentials configured yet, or login failed -- silent no-op
    }

    $data = ttn_qrz_query($session_key, $callsign);

    // Spec: a session key can go invalid (e.g. the server's IP changed).
    // One retry with a forced fresh login before giving up.
    if ($data === 'INVALID_SESSION') {
        $session_key = ttn_qrz_get_session_key(true);
        if (!$session_key) {
            return null;
        }
        $data = ttn_qrz_query($session_key, $callsign);
    }

    return is_array($data) ? $data : null;
}

function ttn_qrz_get_session_key(bool $force_relogin = false): ?string {
    if (!$force_relogin && file_exists(TTN_QRZ_SESSION_CACHE)) {
        $cached = json_decode(file_get_contents(TTN_QRZ_SESSION_CACHE), true);
        // No guaranteed lifetime per spec -- keep a conservative local
        // TTL (23h) just so we don't hold a genuinely stale key forever
        // between the rare invalid-session events that trigger a refetch.
        if ($cached && (time() - ($cached['obtained_at'] ?? 0)) < 82800) {
            return $cached['key'];
        }
    }

    [$user, $pass] = ttn_qrz_credentials();      // v2: same place the admin page saves them
    if (!$user || !$pass) {
        return null;
    }

    $url = 'https://xmldata.qrz.com/xml/current/?' . http_build_query(['username' => $user, 'password' => $pass]);
    $ctx = stream_context_create(['http' => ['timeout' => 5, 'user_agent' => 'TTN-Portal/1.0']]);
    $xml = @file_get_contents($url, false, $ctx);
    if ($xml === false) {
        ttn_qrz_state_write(TTN_QRZ_FAIL_MARK, (string)time());
        return null;
    }

    $parsed = @simplexml_load_string($xml);
    $key = (string)($parsed->Session->Key ?? '');
    if (!$key) {
        error_log('[qrz] login failed: ' . (string)($parsed->Session->Error ?? 'unknown error'));
        ttn_qrz_state_write(TTN_QRZ_FAIL_MARK, (string)time());
        return null;
    }
    @unlink(TTN_QRZ_FAIL_MARK);

    ttn_qrz_state_write(TTN_QRZ_SESSION_CACHE, json_encode(['key' => $key, 'obtained_at' => time()]));
    return $key;
}

function ttn_qrz_query(string $session_key, string $callsign) {
    $url = 'https://xmldata.qrz.com/xml/current/?' . http_build_query(['s' => $session_key, 'callsign' => $callsign]);
    $ctx = stream_context_create(['http' => ['timeout' => 5, 'user_agent' => 'TTN-Portal/1.0']]);
    $xml = @file_get_contents($url, false, $ctx);
    if ($xml === false) {
        $GLOBALS['ttn_qrz_error'] = true;
        return null;
    }

    $parsed = @simplexml_load_string($xml);
    $error = (string)($parsed->Session->Error ?? '');
    if ($error && stripos($error, 'session') !== false && stripos($error, 'invalid') !== false) {
        return 'INVALID_SESSION';
    }
    if (!isset($parsed->Callsign)) {
        if ($error && stripos($error, 'not found') === false) {
            $GLOBALS['ttn_qrz_error'] = true;   // v2: e.g. subscription required -- don't cache as "not found"
            error_log('[qrz] lookup error: ' . $error);
        }
        return null;
    }

    return [
        'callsign' => (string)($parsed->Callsign->call ?? $callsign),
        'name'     => trim(((string)($parsed->Callsign->fname ?? '')) . ' ' . ((string)($parsed->Callsign->name ?? ''))),
        'grid'     => (string)($parsed->Callsign->grid ?? null) ?: null,
        'location' => trim(((string)($parsed->Callsign->addr2 ?? '')) . ', ' . ((string)($parsed->Callsign->state ?? ''))),
    ];
}
