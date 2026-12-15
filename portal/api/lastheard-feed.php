<?php
/**
 * TTN Last-Heard Feed -- public JSON API
 * LOCATION (proposed): portal/api/lastheard-feed.php
 *
 * v3: query logic moved into includes/lastheard-query.php, shared with
 * lastheard.php's server-side initial render, so the two can't drift
 * into separately-maintained copies again (that's what happened
 * between the v1 and v2 rounds this session).
 *
 * ACCESS RULE (technical-learnings.md): last-heard is fully public,
 * never gated itself. Gated: DF/tracking (not in this feed at all),
 * admin tools (not this endpoint), history past a 3-day public window.
 *
 * NOTE ON SHAPE: `events` is a single time-ordered array (most-recent
 * first), not the mode-grouped shape TTN_Bubble_Chart_Design_2026-08-02.md
 * specifies -- that doc's shape is for the separate, not-yet-built
 * bubble-chart component, not this feed. Flagging the conflict here
 * rather than silently picking one; worth a line in that doc or the
 * TodoList confirming this is deliberate.
 *
 * v4: bootstrap fixed per Bobby's live grep-confirmation -- ttn_config.php
 * is at /etc/ttn_config.php (absolute, not a relative includes/ path),
 * and db_row()/db_rows() live in TTN_INCLUDES/db.php, required right
 * after ttn_config.php on both index.php and diag.php -- that require
 * was missing before, so every db_row() call here was an undefined-
 * function fatal, not the graceful degradation the try/catch blocks in
 * lastheard-query.php were meant to provide.
 *
 * v5: conn_log and sys_telemetry column names corrected against live
 * DESCRIBE output (in lastheard-query.php) -- conn_log now also
 * selects `location` for AllStar rows (part of the original design,
 * missing before); sys_telemetry's real columns are is_online/
 * last_keyed_at/recorded_at, not the is_keyed/status/updated_at
 * guessed earlier.
 *
 * v7 (2026-12-13): optional `rollup` key (logged-in only) from the hub
 * Last Heard logger -- see lastheard-query.php v13.
 *
 * v6: same enrich-*.php wiring as lastheard.php -- see that file's
 * header for the full explanation. Kept identical here (same
 * best-effort, file-exists-gated requires) so the feed and the page's
 * initial server render never disagree about which enrichment sources
 * are active, same reasoning that put the query logic in a shared file
 * in the first place.
 */

require_once '/etc/ttn_config.php';
require_once TTN_INCLUDES . '/db.php'; // defines db_row()/db_rows() -- confirmed via index.php/diag.php

// Best-effort enrichment sources -- deliberately NOT require_once,
// since a missing file must not fatal this endpoint.
foreach (['enrich-allstarlink.php', 'enrich-radioid.php', 'enrich-qrz.php'] as $ttn_enrich_file) {
    $ttn_enrich_path = __DIR__ . '/../includes/' . $ttn_enrich_file;
    if (file_exists($ttn_enrich_path)) {
        require_once $ttn_enrich_path;
    }
}
unset($ttn_enrich_file, $ttn_enrich_path);

require_once __DIR__ . '/../includes/lastheard-query.php';
require_once __DIR__ . '/../includes/lh-access.php';   // v8: tier gate

header('Content-Type: application/json');
// fix #11 (2026-12-15): the response differs by login, so no browser or
// proxy may cache it or hand one viewer's copy to another.
header('Cache-Control: private, no-store, max-age=0');
header('Vary: Cookie');

// v8 (2026-12-13 23:20): public = 3 days; older needs the 'history' tier;
// drill-down fields only with 'row_drilldown'; rollup with 'rollup'.
// See includes/lh-access.php -- Bobby assigns features to tiers there.
$days = ttn_lh_allowed_days(isset($_GET['days']) ? (int)$_GET['days'] : 3);

$out = [
    'window_days'     => $days,
    'generated_at'    => date('c'),
    'events'          => ttn_lh_public_events(ttn_lh_feed_events($days)),
    'currently_keyed' => ttn_lastheard_currently_keyed(),
    'access'          => ttn_lh_allowed_features(),
];
// v7 (2026-12-13): per-group rollup from the hub logger, logged-in only
// (same gate as >3-day history). ?rollup=day|week
if (isset($_GET['rollup']) && ttn_lh_can('rollup')) {
    $period = $_GET['rollup'] === 'week' ? 'week' : 'day';
    $out['rollup'] = ttn_lastheard_rollup($period, $period === 'week' ? 56 : 14);
}
echo json_encode($out, JSON_PRETTY_PRINT);
