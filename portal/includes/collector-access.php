<?php
/**
 * Which AllStar nodes a TTN login may put a collector on.
 * 2026-12-14. No admin needed:
 *   - admin: any node.
 *   - anyone else: nodes whose system's trustee callsign is their login
 *     callsign, plus nodes on sites granted to them in operator_site_access.
 *
 * Fix #3 (2026-12-14 23:30):
 *   - an empty callsign never matches (empty login callsign or empty
 *     systems.callsign used to match each other);
 *   - inactive logins get nothing;
 *   - the same rule is re-checked from the database for the login that
 *     made a setup code at the moment the node trades it
 *     (ttn_collector_op_may), so a login switched off or taken off a site
 *     after making a code can't finish an install.
 * Login callsigns are set only by an admin (admin/operators.php); there is
 * no self-signup and the profile page can't change a callsign.
 */
require_once TTN_INCLUDES . '/auth.php';

/** Nodes this operator id may enroll, from the DB (not the session). */
function ttn_collector_nodes_for(int $op_id): array {
    $op = db_row("SELECT id, callsign, role, is_active FROM operators WHERE id = ?", [$op_id]);
    if (!$op || !(int)$op['is_active']) return [];
    $sql = "SELECT a.asl_number AS node, COALESCE(a.label, s.label) AS label, s.callsign
              FROM sys_asl a JOIN systems s ON s.id = a.system_id";
    if ($op['role'] === 'admin') {
        $rows = db_rows("$sql ORDER BY a.asl_number+0");
    } else {
        $call = trim((string)$op['callsign']);
        $rows = db_rows("$sql WHERE (? <> '' AND TRIM(s.callsign) <> '' AND UPPER(TRIM(s.callsign)) = UPPER(?))
                            OR s.site_id IN (SELECT site_id FROM operator_site_access WHERE operator_id = ?)
                          ORDER BY a.asl_number+0", [$call, $call, $op_id]);
    }
    $out = [];
    foreach ($rows as $r) $out[(string)$r['node']] = $r;
    return $out;
}

function ttn_collector_op_may(int $op_id, string $node): bool {
    if (!ctype_digit($node)) return false;
    $op = db_row("SELECT role, is_active FROM operators WHERE id = ?", [$op_id]);
    if (!$op || !(int)$op['is_active']) return false;
    if ($op['role'] === 'admin') return true;
    return isset(ttn_collector_nodes_for($op_id)[$node]);
}

/** Signed-in viewer's nodes (My Collectors page). */
function ttn_collector_my_nodes(): array {
    $op = ttn_current_operator();
    return $op ? ttn_collector_nodes_for((int)$op['id']) : [];
}

function ttn_collector_may(string $node): bool {
    $op = ttn_current_operator();
    return $op ? ttn_collector_op_may((int)$op['id'], $node) : false;
}
