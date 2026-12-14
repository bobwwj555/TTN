<?php
/**
 * QRZ cache tool. CLI only. 2026-12-14.
 *   php /var/www/html/cron/qrz-lookup.php W4BWW        look up one call (uses/fills the cache)
 *   php /var/www/html/cron/qrz-lookup.php W4BWW --fresh  ask QRZ even if cached
 *   php /var/www/html/cron/qrz-lookup.php --stats      cache counts
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once '/etc/ttn_config.php';
require_once TTN_INCLUDES . '/db.php';
require_once TTN_INCLUDES . '/enrich-qrz.php';
$a = $argv[1] ?? '';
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
