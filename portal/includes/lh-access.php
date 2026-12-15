<?php
/**
 * TTN Last Heard -- public vs login split, tier gate.
 * LOCATION: portal/includes/lh-access.php
 * 2026-12-13 23:20 -- per Bobby's Aug 2 / Aug 12 split.
 *
 * PUBLIC (no login): last 3 days -- time, callsign, node, mode, talkgroup,
 * duration, relay badges; filter chips + callsign search on that window;
 * guest book with Icecast listener count and GeoIP town/state only.
 *
 * Everything else is a FEATURE KEY assigned to a TIER. Bobby sets who gets
 * what; this file only provides the gate.
 *
 * Tiers (Bobby's names) map onto the portal's existing operators.role
 * hierarchy (viewer < operator < site_admin < admin, includes/auth.php):
 *     monitor (monitor-annotate) -> viewer
 *     ops                        -> operator
 *     root                       -> admin
 * Override in /etc/ttn_config.php:
 *     define('TTN_TIER_ROLES', ['monitor' => 'viewer', 'ops' => 'operator', 'root' => 'admin']);
 *
 * Feature -> tier defaults below are PLACEHOLDERS (most restrictive that
 * still makes sense). Override any of them:
 *     define('TTN_LH_FEATURE_TIERS', ['history' => 'monitor', 'ip_addresses' => 'root', ...]);
 * A feature set to 'public' needs no login; an unknown feature is denied.
 */

// v2 (2026-12-13 23:50): use the portal's real login session. The portal
// names its session (TTN_SESSION_NAME, includes/auth.php); a bare
// session_start() opened PHP's default session instead, so signed-in
// users were treated as public on Last Heard.
if (defined('TTN_INCLUDES') && file_exists(TTN_INCLUDES . '/auth.php')) {
    require_once TTN_INCLUDES . '/auth.php';
}

const TTN_LH_FEATURE_TIER_DEFAULTS = [
    // built now
    'history'          => 'monitor', // Last Heard older than 3 days
    'rollup'           => 'monitor', // daily/weekly per-group counts panel
    'row_drilldown'    => 'monitor', // fix #7: matches 'notes' (Bobby 2026-12-15) -- source radio ID, node path (via label, nodes behind link, group), which TTN nodes heard it, notes
    // reserved -- gate exists, feature not built yet
    'callsign_history' => 'monitor', // per-callsign history pages
    'notes'            => 'monitor', // add notes to rows (monitor-annotate tier) -- built v2
    'corrections'      => 'ops',     // correct a row's callsign, withdraw a correction -- built v2
    'ip_addresses'     => 'root',    // every IP: node connections, Icecast listeners, guest book raw entries
    'guestbook_raw'    => 'root',
    'admin_page'       => 'ops',     // corrections, notes, review queue
    'tag_edit'         => 'root',    // tags.ini / group tagging
    'review_queue'     => 'root',    // Bobby self-review queue
    'untagged_report'  => 'ops',
    'collector_status' => 'ops',     // per-node collector status
    'collector_tokens' => 'root',
    'qrz'              => 'monitor', // QRZ name/location on rows (local cache); never public
];

const TTN_LH_PUBLIC_DAYS = 3;

function ttn_lh_tier_roles(): array {
    return defined('TTN_TIER_ROLES') ? TTN_TIER_ROLES
        : ['monitor' => 'viewer', 'ops' => 'operator', 'root' => 'admin'];
}

function ttn_lh_feature_tier(string $feature): ?string {
    $map = TTN_LH_FEATURE_TIER_DEFAULTS;
    if (defined('TTN_LH_FEATURE_TIERS')) {
        $map = array_merge($map, TTN_LH_FEATURE_TIERS);
    }
    return $map[$feature] ?? null;
}

function ttn_lh_session(): void {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        function_exists('ttn_session_start') ? ttn_session_start() : @session_start();
    }
}

/** Same hierarchy as includes/auth.php ttn_has_role(); used if auth.php isn't loaded. */
function ttn_lh_has_role(string $role): bool {
    if (function_exists('ttn_has_role')) {
        return ttn_has_role($role);
    }
    if (empty($_SESSION['operator_id'])) {
        return false;
    }
    $h = ['viewer' => 1, 'operator' => 2, 'site_admin' => 3, 'admin' => 4];
    return ($h[$_SESSION['role'] ?? ''] ?? 0) >= ($h[$role] ?? 99);
}

/** Can the current visitor use this feature? */
function ttn_lh_can(string $feature): bool {
    ttn_lh_session();
    $tier = ttn_lh_feature_tier($feature);
    if ($tier === null) {
        return false;
    }
    if ($tier === 'public') {
        return true;
    }
    $role = ttn_lh_tier_roles()[$tier] ?? null;
    return $role !== null && ttn_lh_has_role($role);
}

/** v2: events for the feed/page -- corrections applied, notes counted. */
function ttn_lh_feed_events(int $days): array {
    $events = ttn_lastheard_events($days);
    ttn_lh_apply_annotations($events, ttn_lh_can('row_drilldown'));
    return $events;
}

/** Feature keys the current visitor may use (sent to the page's JS). */
function ttn_lh_allowed_features(): array {
    $keys = array_keys(TTN_LH_FEATURE_TIER_DEFAULTS);
    if (defined('TTN_LH_FEATURE_TIERS')) {
        $keys = array_unique(array_merge($keys, array_keys(TTN_LH_FEATURE_TIERS)));
    }
    return array_values(array_filter($keys, 'ttn_lh_can'));
}

/** Days actually served: public gets at most 3; 'history' tier up to 90. */
function ttn_lh_allowed_days(int $requested): int {
    $requested = max(1, $requested);
    return ttn_lh_can('history') ? min($requested, 90) : min($requested, TTN_LH_PUBLIC_DAYS);
}

/**
 * Strip drill-down fields from events unless the visitor has
 * 'row_drilldown'. Public keeps: time, callsign/link owner, node, mode,
 * talkgroup (detail), duration, relay badges, plus the fields the public
 * page needs to render them (group for the TTN / Linked chips, location
 * line, enrichment names).
 */
function ttn_lh_public_events(array $events): array {
    if (ttn_lh_can('row_drilldown')) {
        return $events;
    }
    // Fix #6 (2026-12-14): ALLOW-list. Only these fields leave the server
    // for a public visitor; anything a query adds later stays private until
    // it's listed here. None of these is an IP address or a raw conn-log
    // column (no src_id, rpt_id, color_code, slot, hub/session ids).
    static $pub = ['mode', 'callsign', 'detail', 'location', 'connected_at', 'disconnected_at', 'duration_s',
        'group', 'group_label', 'link_owner', 'talker_source', 'talker_node',
        'relayed_to', 'carried_to', 'relayed_from', 'relayed_via_link_node', 'relay_unmatched',
        'event_key', 'corrected'];
    // enrichment: public directory data only (radioid.net, AllStarLink node
    // list); QRZ is subscriber data and never public.
    static $pub_enrich = ['radioid' => ['name', 'city', 'state'], 'allstarlink' => ['freq', 'ctcss']];
    $out = [];
    foreach ($events as $e) {
        $p = array_intersect_key($e, array_flip($pub));
        foreach ($pub_enrich as $src => $fields) {
            if (!empty($e['enrich'][$src]) && is_array($e['enrich'][$src])) {
                $p['enrich'][$src] = array_intersect_key($e['enrich'][$src], array_flip($fields));
            }
        }
        $out[] = $p;
    }
    return $out;
}
