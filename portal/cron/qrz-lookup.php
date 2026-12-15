<?php
/**
 * QRZ cache tool. CLI only. 2026-12-14.
 *   php /var/www/html/cron/qrz-lookup.php W4BWW        look up one call (uses/fills the cache)
 *   php /var/www/html/cron/qrz-lookup.php W4BWW --fresh  ask QRZ even if cached
 *   php /var/www/html/cron/qrz-lookup.php --stats      cache counts
 *   php /var/www/html/cron/qrz-lookup.php --warm [N]   fix #10: fill the cache for callsigns
 *        heard in the last 3 days that radioid.net didn't name (at most N new QRZ
 *        lookups, default 60, 1 s apart). Run by ttn-qrz-warm.timer every 15 min as
 *        www-data. Page loads only READ the cache now -- they never call QRZ.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once '/etc/ttn_config.php';
require_once TTN_INCLUDES . '/db.php';
require_once TTN_INCLUDES . '/enrich-qrz.php';
$a = $argv[1] ?? '';
if ($a === '--warm') {
    require_once TTN_INCLUDES . '/lastheard-query.php';
    $max = max(1, min(500, (int)($argv[2] ?? 60)));
    [$u] = ttn_qrz_credentials();
    if (!$u) { echo "warm: no QRZ username saved -- nothing to do\n"; exit(0); }
    if (!ttn_qrz_session_ok()) { echo "warm: QRZ login failed in the last 15 min -- skipping this run\n"; exit(0); }
    $events = ttn_lastheard_events(3);           // enrichment here never calls QRZ (no login session in CLI)
    $calls = [];
    foreach ($events as $e) {
        if (!empty($e['enrich']['radioid']['name']) || empty($e['callsign'])) continue;
        $c = ttn_qrz_normalize((string)$e['callsign']);
        if ($c) $calls[$c] = true;
    }
    $todo = [];
    foreach (array_keys($calls) as $c) {
        $row = db_row("SELECT found, UNIX_TIMESTAMP(fetched_at) t FROM lh_qrz_cache WHERE callsign = ?", [$c]);
        $fresh = $row && (time() - (int)$row['t']) < ($row['found'] ? TTN_QRZ_TTL_FOUND : TTN_QRZ_TTL_MISSING);
        if (!$fresh) $todo[] = $c;
    }
    $done = $found = 0;
    foreach (array_slice($todo, 0, $max) as $c) {
        if (!ttn_qrz_session_ok()) { echo "warm: QRZ login failed -- stopping\n"; break; }
        $r = ttn_qrz_fetch_into_cache($c);
        $done++; if ($r) $found++;
        usleep(1000000);
    }
    printf("warm: %d callsigns heard, %d need QRZ, looked up %d (%d found), %d left for next run\n",
        count($calls), count($todo), $done, $found, max(0, count($todo) - $done));
    exit(0);
}
if ($a === '--stats') {
    $r = db_row("SELECT COUNT(*) n, SUM(found) f, MAX(fetched_at) last FROM lh_qrz_cache");
    echo "cached: {$r['n']}  found: " . (int)$r['f'] . "  newest: {$r['last']}\n";
    echo 'QRZ login: ' . (ttn_qrz_session_ok() ? 'ok / not tried' : 'FAILED in the last 15 min (check API Credentials)') . "\n";
    exit;
}
$c = ttn_qrz_normalize($a);
if (!$c) { fwrite(STDERR, "usage: qrz-lookup.php <CALLSIGN> [--fresh] | --stats\n"); exit(1); }
[$u] = ttn_qrz_credentials();
if (!$u) { echo "no QRZ username saved -- enter it on Admin > API Credentials\n"; exit(1); }
if (in_array('--fresh', $argv, true)) db_execute("DELETE FROM lh_qrz_cache WHERE callsign = ?", [$c]);
@unlink(TTN_QRZ_FAIL_MARK);
$r = ttn_qrz_cached($c);
echo $r ? "$c: {$r['name']} | {$r['location']} | {$r['grid']}\n"
        : "$c: not found" . (ttn_qrz_session_ok() ? '' : ' (QRZ login failed -- check username/password and that the QRZ account has an XML subscription)') . "\n";
