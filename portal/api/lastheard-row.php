<?php
/**
 * TTN Last Heard -- row drill-down, notes and corrections.
 * LOCATION: portal/api/lastheard-row.php
 * 2026-12-13 23:50.
 *
 * GET  ?key=<mode|detail|connected_at>[&hub_id=N]
 *      -> detail for one row (row_drilldown tier): hub session detail for
 *         AllStar rows (via node, nodes behind the link with astdb calls,
 *         whole tree at keyup, TTN nodes linked then), notes, corrections,
 *         a fresh CSRF token, and what this viewer may do.
 * POST action=note        key, body                  (notes tier)
 *      action=correction  key, value (callsign), body (corrections tier)
 *      action=withdraw    id                         (corrections tier)
 *      csrf_token required; the reply carries the next token.
 */

require_once '/etc/ttn_config.php';
require_once TTN_INCLUDES . '/db.php';
require_once __DIR__ . '/../includes/lastheard-query.php';
require_once __DIR__ . '/../includes/lh-access.php';

header('Content-Type: application/json');
// fix #11 (2026-12-15): the response differs by login, so no browser or
// proxy may cache it or hand one viewer's copy to another.
header('Cache-Control: private, no-store, max-age=0');
header('Vary: Cookie');

function lh_row_out(int $code, array $body): void {
    http_response_code($code);
    echo json_encode($body);
    exit;
}

// Fix #7 (2026-12-15): each action checks its own feature only. Reading a
// row needs row_drilldown; adding a note needs 'notes'; corrections need
// 'corrections' (checked below). Bobby: notes = monitor (any signed-in login).
$is_post = $_SERVER['REQUEST_METHOD'] === 'POST';
if (!$is_post && !ttn_lh_can('row_drilldown')) {
    lh_row_out(403, ['error' => 'sign in to see row detail']);
}
if ($is_post && !ttn_lh_can('notes') && !ttn_lh_can('corrections')) {
    lh_row_out(403, ['error' => 'sign in to add notes']);
}

$me = function_exists('ttn_current_operator') ? ttn_current_operator() : null;
$key = (string)($_REQUEST['key'] ?? '');
$needs_key = !($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'withdraw');
if ($needs_key && !preg_match('/^(AllStar|DMR|P25)\|[^|]{0,32}\|\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $key)) {
    lh_row_out(400, ['error' => 'bad key']);
}

// ---- POST: note / correction / withdraw ---------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!function_exists('ttn_csrf_verify') || !ttn_csrf_verify($_POST['csrf_token'] ?? null)) {
        lh_row_out(403, ['error' => 'stale form -- reopen the row', 'csrf' => ttn_csrf_token()]);
    }
    $action = (string)($_POST['action'] ?? '');
    $author = ['author_id' => (int)($me['id'] ?? 0), 'author_call' => (string)($me['callsign'] ?? '?')];
    try {
        if ($action === 'note') {
            if (!ttn_lh_can('notes')) lh_row_out(403, ['error' => 'no permission', 'csrf' => ttn_csrf_token()]);
            $body = trim((string)($_POST['body'] ?? ''));
            if ($body === '' || mb_strlen($body) > 2000) lh_row_out(400, ['error' => 'note is empty or too long', 'csrf' => ttn_csrf_token()]);
            db_insert('lh_annotation', $author + ['event_key' => $key, 'kind' => 'note', 'body' => $body]);
        } elseif ($action === 'correction') {
            if (!ttn_lh_can('corrections')) lh_row_out(403, ['error' => 'no permission', 'csrf' => ttn_csrf_token()]);
            $val = strtoupper(trim((string)($_POST['value'] ?? '')));
            if (!preg_match('/^[A-Z0-9\/]{3,12}(-[A-Z0-9]{1,3})?$/', $val)) lh_row_out(400, ['error' => 'not a callsign', 'csrf' => ttn_csrf_token()]);
            db_execute("UPDATE lh_annotation SET active = 0 WHERE event_key = ? AND kind = 'correction' AND field = 'callsign'", [$key]);
            db_insert('lh_annotation', $author + ['event_key' => $key, 'kind' => 'correction', 'field' => 'callsign',
                'value' => $val, 'body' => trim((string)($_POST['body'] ?? '')) ?: null]);
        } elseif ($action === 'withdraw') {
            if (!ttn_lh_can('corrections')) lh_row_out(403, ['error' => 'no permission', 'csrf' => ttn_csrf_token()]);
            db_execute("UPDATE lh_annotation SET active = 0 WHERE id = ? AND kind = 'correction'", [(int)($_POST['id'] ?? 0)]);
        } else {
            lh_row_out(400, ['error' => 'unknown action', 'csrf' => ttn_csrf_token()]);
        }
    } catch (\Throwable $e) {
        error_log('[lastheard-row] ' . $e->getMessage());
        lh_row_out(500, ['error' => 'save failed (is the lh_annotation table created?)', 'csrf' => ttn_csrf_token()]);
    }
    lh_row_out(200, ['ok' => true, 'csrf' => ttn_csrf_token()]);
}

// ---- GET: detail ------------------------------------------------------------------
[$mode, $detail, $at] = explode('|', $key, 3);
$out = [
    'key' => $key,
    'csrf' => function_exists('ttn_csrf_token') ? ttn_csrf_token() : null,
    'can' => ['notes' => ttn_lh_can('notes'), 'corrections' => ttn_lh_can('corrections')],
    'hub' => null,
    'annotations' => [],
];

// AllStar rows from the hub logger: full session detail (behind-link nodes,
// tree at keyup, TTN nodes linked then).
$hub_id = (int)($_GET['hub_id'] ?? 0);
if ($mode === 'AllStar' && $hub_id) {
    $t = strtotime($at . ' UTC');
    $r = ttn_lh_hub_get('/v1/sessions', ['since' => $t - 2, 'until' => $t + 2, 'via' => $detail, 'detail' => 1, 'limit' => 20]);
    foreach ($r['sessions'] ?? [] as $s) {
        if ((int)$s['id'] === $hub_id) {
            $out['hub'] = array_intersect_key($s, array_flip([
                'via_node', 'via_label', 'via_info', 'start', 'end', 'duration_s', 'end_reason',
                'behind', 'behind_info', 'behind_method', 'group', 'group_label', 'group_confidence',
                'talker', 'talker_call', 'talker_source', 'tree', 'ttn_linked', 'tree_info', 'tree_label']));
            // Callsign for every tree node: hub astdb first; TTN's own private
            // nodes (1800/1801/1900/1901) aren't in AllStarLink's node list, so
            // fill any gap from sys_asl -- TTN's own node table.
            $tree = array_map('strval', $out['hub']['tree'] ?? []);
            $info = $out['hub']['tree_info'] ?? [];
            $missing = array_values(array_filter($tree, fn($n) => empty($info[$n])));
            if ($missing) {
                foreach (ttn_lh_sys_asl_map($missing) as $n => $a) {
                    if (!empty($a['callsign'])) $info[$n] = $a['callsign'];
                }
            }
            $out['hub']['tree_info'] = $info ?: (object)[];
            break;
        }
    }
}

try {
    $out['annotations'] = db_rows("SELECT id, kind, field, value, body, author_call, created_at, active
                                   FROM lh_annotation WHERE event_key = ? ORDER BY id", [$key]);
} catch (\Throwable $e) {
    $out['annotations_error'] = 'lh_annotation table not created yet';
}

lh_row_out(200, $out);
