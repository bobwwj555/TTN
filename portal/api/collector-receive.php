<?php
/**
 * TTN remote collector relay. LOCATION: portal/api/collector-receive.php
 * 2026-12-14 00:25.
 *
 * Remote nodes (first: 40245) POST their key events here over HTTPS with
 * header X-TTN-Collector: <token>. The token picks the host node -- the
 * body's own claims are never trusted for that. Valid posts are relayed to
 * the hub logger's private API (/v1/collect, reachable only from CT713),
 * which stores them and matches them to the hub's own keyups.
 */
require_once '/etc/ttn_config.php';
require_once TTN_INCLUDES . '/db.php';
require_once __DIR__ . '/../includes/lastheard-query.php';

header('Content-Type: application/json');
function cr_out(int $c, array $b): void { http_response_code($c); echo json_encode($b); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') cr_out(405, ['error' => 'POST only']);
$tok = trim((string)($_SERVER['HTTP_X_TTN_COLLECTOR'] ?? ''));
if (strlen($tok) < 32) cr_out(401, ['error' => 'no token']);
try {
    $row = db_row("SELECT id, host_node FROM lh_collector WHERE token_sha256 = ? AND active = 1", [hash('sha256', $tok)]);
} catch (\Throwable $e) {
    cr_out(503, ['error' => 'collector table missing']);
}
if (!$row) cr_out(401, ['error' => 'bad token']);

$raw = file_get_contents('php://input', false, null, 0, 512 * 1024);
$body = json_decode((string)$raw, true);
if (!is_array($body)) cr_out(400, ['error' => 'bad json']);
$keys = is_array($body['keys'] ?? null) ? $body['keys'] : [];
if (count($keys) > 500) cr_out(413, ['error' => 'max 500 keys per post']);
$clean = [];
foreach ($keys as $k) {
    $src = (string)($k['source'] ?? '');
    if (!preg_match('/^(local|[A-Za-z0-9\/-]{1,16})$/', $src)) continue;
    $clean[] = ['source' => $src, 'start_ts' => (float)($k['start_ts'] ?? 0),
                'end_ts' => isset($k['end_ts']) && $k['end_ts'] !== null ? (float)$k['end_ts'] : null];
}
$version = substr((string)($body['version'] ?? ''), 0, 120);
$banner  = substr((string)($body['banner'] ?? ''), 0, 120);

$fwd = ['host_node' => $row['host_node'], 'version' => $version, 'banner' => $banner, 'keys' => $clean];
if (isset($body['sent_ts']) && is_numeric($body['sent_ts'])) {
    $fwd['sent_ts'] = (float)$body['sent_ts'];   // node's clock; the hub corrects key times with it
}
$res = ttn_lh_hub_post('/v1/collect', $fwd);
try {
    db_execute("UPDATE lh_collector SET last_seen = NOW(), version = ? WHERE id = ?", [$version ?: null, $row['id']]);
} catch (\Throwable $e) { }
if ($res === null) cr_out(502, ['error' => 'hub unreachable -- keep queue and retry']);
cr_out(200, $res);
