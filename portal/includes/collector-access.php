<?php
/**
 * Which AllStar nodes a signed-in TTN login may put a collector on.
 * 2026-12-14. No admin needed:
 *   - admin: any node.
 *   - anyone else: nodes whose system's trustee callsign is their login
 *     callsign, plus nodes on sites granted to them in operator_site_access.
 */
require_once TTN_INCLUDES . '/auth.php';

function ttn_collector_my_nodes(): array {
    $op = ttn_current_operator();
    if (!$op) return [];
    $sql = "SELECT a.asl_number AS node, COALESCE(a.label, s.label) AS label, s.callsign
              FROM sys_asl a JOIN systems s ON s.id = a.system_id";
    if (ttn_has_role('admin')) {
        $rows = db_rows("$sql ORDER BY a.asl_number+0");
    } else {
        $rows = db_rows("$sql WHERE UPPER(s.callsign) = UPPER(?)
                            OR s.site_id IN (SELECT site_id FROM operator_site_access WHERE operator_id = ?)
                          ORDER BY a.asl_number+0", [$op['callsign'], $op['id']]);
    }
    $out = [];
    foreach ($rows as $r) $out[(string)$r['node']] = $r;
    return $out;
}

function ttn_collector_may(string $node): bool {
    if (!ctype_digit($node)) return false;
    if (ttn_has_role('admin')) return true;
    return isset(ttn_collector_my_nodes()[$node]);
}
