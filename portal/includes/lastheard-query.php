<?php
/**
 * TTN Last-Heard -- shared query logic
 * LOCATION (proposed): portal/includes/lastheard-query.php
 *
 * Single source of truth for both api/lastheard-feed.php and
 * lastheard.php's initial server-side render, so the two can no longer
 * drift into two separately-maintained copies of the same queries
 * (which is exactly what happened between rounds this session).
 *
 * Assumes the caller has already required BOTH /etc/ttn_config.php
 * (defines TTN_HUB_SYSTEM_ID, TTN_INCLUDES) AND TTN_INCLUDES.'/db.php'
 * (defines db_row()/db_rows()) -- confirmed as two separate requires
 * via index.php/diag.php. Without db.php, every call below is an
 * undefined-function fatal, not a caught exception.
 *
 * ENRICHMENT WIRING (added this round -- previously the five
 * enrich-*.php modules existed as standalone functions with no call
 * site anywhere in this file, so nothing they returned ever reached a
 * real last-heard row despite being fully built and tested). See
 * ttn_lastheard_enrich_events() below for what's wired, what's
 * deliberately not, and why. The caller optionally requires whichever
 * of includes/enrich-allstarlink.php, includes/enrich-radioid.php,
 * includes/enrich-qrz.php it has deployed -- every enrichment call
 * here is guarded by function_exists(), so this file works whether
 * zero, some, or all three are present, and each one activates
 * automatically the moment its file lands alongside this one.
 *
 * v7 (2026-09-26): AllStar events switched from conn_log (connect/
 * disconnect records tailed off connectlog) to ptt_log (real AMI
 * key/unkey transitions captured live by node_server/ttn-ptt-listener.php
 * + api/ptt-event-receive.php, built and verified against a real
 * transmission earlier the same session -- see
 * claude/TTN_Session_Update_2026-09-25_1940.md). Replaced, not unioned,
 * per Bobby's explicit direction. Full reasoning is inline in
 * ttn_lastheard_events() below, next to the new query.
 *
 * v8 (2026-09-26, later same day): the follow-up v7 itself flagged --
 * ttn_lastheard_currently_keyed()'s AllStar branch switched from
 * sys_telemetry (is_online -- "is the AMI connection up") to ptt_log
 * (is someone actually transmitting right now). AllStar's shape in the
 * return array changed from a single object-or-null to a list, matching
 * DMR/P25's existing shape -- see that function's own comment for why.
 * lastheard.php's renderKeyed() is updated in the same patch to match;
 * a mismatched shape there would silently break (or blank) the AllStar
 * box.
 *
 * v9 (2026-09-26, later same day): ttn_lastheard_currently_keyed()'s
 * `stale` flag now excludes a row instead of just labeling it -- a
 * missed end event (a 'key'/open connection with no matching
 * 'unkey'/disconnect for >5min) isn't a real live keyup, confirmed live
 * against node 40245 sitting "currently keyed" for 20+ minutes off one
 * missed unkey. See that function's own comment for the incident.
 *
 * v10 (2026-09-26, later same day): ttn_lastheard_events()'s DMR/P25
 * rows now carry a `relayed_from` field naming the AllStar node that
 * triggered them, when one keyed shortly before -- confirmed against a
 * full day's real data that these are a genuine event-triggered relay
 * through the DVSwitch bridge, not an independent heartbeat. See that
 * function's own comment for the evidence. lastheard.php's renderFeed()
 * is updated in the same patch to display it.
 *
 * v11 (2026-09-26, later same day): ttn_lastheard_events() now dedupes
 * exact-duplicate rows (same mode, same node/talkgroup, same displayed
 * second) -- confirmed live that node 40245 wrote several such AllStar
 * duplicates, one of which cascaded into a duplicate P25 relay row too.
 * Display-layer fix only; the write-side cause is separate and needs
 * its own fix on a different host/deploy path. See that function's own
 * comment for the confirmed evidence.
 *
 * v12 (2026-09-26, later same day): a registered sys_asl callsign
 * ending in "-L" (EchoLink's own link/proxy-node convention -- see
 * ttn_is_link_node_callsign() below) is never shown as that node's
 * live occupant, in either ttn_lastheard_currently_keyed()'s AllStar
 * box or ttn_lastheard_events()'s relay-attribution tagging. Confirmed
 * live: node 1900 ("W4BWW-L", Bobby's own EchoLink link node) alternated
 * key/unkey in lockstep with node 450331 for an entire real two-way
 * EchoLink QSO -- both the currently-keyed box and the relay tagging
 * were crediting BOTH sides of that conversation to Bobby, since a link
 * node's sys_asl row records who set it up, not who's occupying it at
 * any given moment (the same distinction already forced on DMR's fixed
 * src_id/node 1800 earlier this session). This is the interim fix Bobby
 * asked for: stop crediting the owner, don't fabricate a real remote
 * callsign. Real per-occupant attribution needs Asterisk/app_rpt's own
 * EchoLink connection tracking (AMI status or its own connect/disconnect
 * log) -- not reachable from this session yet, still open.
 */

/**
 * A sys_asl callsign ending in "-L" is a Link-type registration --
 * EchoLink's own convention for a bridge/proxy node a ham sets up,
 * distinct from their own live PTT (confirmed against echolink.org's
 * validation lookup for W4BWW: three separate registered nodes under
 * one callsign, W4BWW/base, W4BWW-L/link, W4BWW-R/repeater). A link
 * node's registered owner is who configured it, not necessarily who's
 * occupying it right now -- see this file's v12 header note for the
 * confirmed incident that made this the authoritative signal instead of
 * a guess (previously flagged in ttn_lastheard_enrich_events() below as
 * blocked on exactly this unresolved question).
 */
/**
 * v17 (2026-12-13 23:05): linked non-TTN node rows read "WA4ADT 40245
 * (link)" (link_owner); behind-count / group note move to a tooltip.
 *
 * v16 (2026-12-13 22:45): hub + ptt_log hybrid for AllStar history --
 * ptt_log before the hub's first keyup, hub after. See ttn_lh_hub_first_start().
 *
 * v15 (2026-12-13 22:25): one transmission = one entry -- bridge
 * relays fold into their AllStar keyup, digital-side talkers stay as
 * their own entry with the AllStar carry folded in. See
 * ttn_lh_merge_transmissions(). Replaces v14's ttn_lh_bridge_talkers().
 *
 * v14 (2026-12-13, later): ECR/ASL findings folded in -- IAX clients
 * by name, EchoLink caller as talker (hub watches node 1900's own link
 * list), DMR/P25 talker from the bridge-log tables onto the AllStar row,
 * astdb description. See ttn_lh_merge_transmissions() (v15).
 *
 * v13 (2026-12-13): hub-side Last Heard source.
 *
 * The hub (VM700, node 65392) now runs its own logger (ttn-lh-logger:
 * AMI RPT_ALINKS/RPT_LINKS -> SQLite) and a LAN-only read API
 * (ttn-lh-api, port 8095). Each AllStar row from it is one whole keyup:
 * start, end, duration, the direct link that carried it, what sat behind
 * that link, and a group tag from the hub's /etc/ttn-lh/tags.ini (TTN /
 * N2KEJ 6m / AL group / ambiguous ...).
 *
 * OFF until /etc/ttn_config.php defines TTN_LH_API_URL, e.g.
 *     define('TTN_LH_API_URL', 'http://172.20.7.5:8095');
 * Undefined, unreachable, or erroring -> returns null and every caller
 * falls back to the existing ptt_log path unchanged. 2 s timeout so a
 * hub outage can't hang the page.
 */
/**
 * Fix #4 (2026-12-14): the hub API needs a shared secret. It lives in
 * /etc/ttn/lh_api_secret on CT713 (root:www-data 0640), never in the repo.
 */
function ttn_lh_hub_auth_header(): string {
    static $h = null;
    if ($h === null) {
        $k = @file_get_contents('/etc/ttn/lh_api_secret');
        $k = $k === false ? '' : trim($k);
        if ($k === '') error_log('[lastheard] /etc/ttn/lh_api_secret missing or unreadable -- hub API will refuse');
        $h = $k === '' ? '' : "X-TTN-LH-Key: $k\r\n";
    }
    return $h;
}

function ttn_lh_hub_get(string $path, array $query = []): ?array {
    static $memo = [];
    if (!defined('TTN_LH_API_URL') || !TTN_LH_API_URL) {
        return null;
    }
    $url = rtrim(TTN_LH_API_URL, '/') . $path . ($query ? '?' . http_build_query($query) : '');
    if (array_key_exists($url, $memo)) {
        return $memo[$url];
    }
    $ctx = stream_context_create(['http' => ['timeout' => 2, 'ignore_errors' => true, 'header' => ttn_lh_hub_auth_header()]]);
    $body = @file_get_contents($url, false, $ctx);
    $data = null;
    if ($body !== false) {
        $data = json_decode($body, true);
        if (!is_array($data) || isset($data['error'])) {
            error_log('[lastheard] hub API ' . $path . ' bad response: ' . substr((string)$body, 0, 200));
            $data = null;
        }
    } else {
        error_log('[lastheard] hub API unreachable: ' . $url);
    }
    return $memo[$url] = $data;
}

/**
 * v15 (2026-12-13 22:25): ONE TRANSMISSION = ONE LAST HEARD ENTRY.
 *
 * Problem: one AllStar keyup showed as 3 rows -- the AllStar row plus a
 * DMR relay (TG 65392 / W4BWW) and a P25 relay (276 / W4BWW) as the
 * DVSwitch bridge passed it on. Counts tripled; the real talker got buried.
 *
 * Where the DMR/P25 rows come from: ttn_topology.dmr_conn_log /
 * p25_conn_log on CT713, written by the DVSwitch logger on CT711
 * (MMDVM_Bridge / P25 logs). NOT ttn-ptt-listener (that only writes
 * AllStar key/unkey to ptt_log). This merge runs on what this file
 * reads, so the page and its row count match the hub logger, which
 * already counts one session per keyup.
 *
 * Rules:
 *  A. Bridge-identity digital row (src_id or callsign in
 *     TTN_LH_BRIDGE_IDS: the gateway's own W4BWW / DMR ID 3147984 -- not
 *     the talkgroup, since TG 65392 / P25 276 carry real users too) that starts 0..TTN_LH_RELAY_WINDOW s after an AllStar
 *     keyup = that keyup passing through the bridge. Folded into the
 *     AllStar entry as relayed_to: [DMR, P25]; no row of its own.
 *  B. Digital row that is NOT bridge identity = a digital-side talker.
 *     Kept as its own entry (callsign from the bridge log). The AllStar
 *     keyup on its bridge leg (1800 DMR / 1801 P25, +-TTN_LH_BRIDGE_WINDOW
 *     s) and any bridge-identity relay of it to the other digital mode
 *     are folded in as carried_to: [AllStar, P25].
 *  C. Bridge-identity row with no AllStar keyup in the window: kept as
 *     its own entry, marked relay_unmatched (origin not seen -- e.g. a
 *     link node filtered off the public feed).
 *
 * RELAY WINDOW: asked for "a couple of seconds". Measured on 2026-09-26
 * (v10 note below): an isolated keyup's relay row lands ~62-63 s after
 * the AllStar key, near 0 s in bursts. A 2 s window would leave most
 * relays unfolded, so the default is 90 s. Set
 * define('TTN_LH_RELAY_WINDOW', 2) in /etc/ttn_config.php if the CT711
 * timing is tighter now. Folding picks the MOST RECENT AllStar keyup
 * before the relay row, same as v10.
 *
 * Bridge IDs and leg map are defaults to confirm, overridable:
 *   define('TTN_LH_BRIDGE_IDS', ['W4BWW', '3147984']);
 *   define('TTN_LH_BRIDGE_LEGS', ['1800' => 'DMR', '1801' => 'P25']);
 * Caveat: Bobby keying his own DMR/P25 radio as W4BWW within the window
 * of an AllStar keyup would be folded as a relay.
 */
function ttn_lh_is_bridge_row(array $d, array $ids): bool {
    // Talker identity only (src_id / callsign). NOT the talkgroup: TG 65392
    // and P25 276 are where everyone on the digital side talks, so a real
    // DMR user on TG 65392 must not be mistaken for the bridge.
    foreach (['src_id', 'callsign'] as $k) {
        if (isset($d[$k]) && $d[$k] !== '' && in_array(strtoupper((string)$d[$k]), $ids, true)) {
            return true;
        }
    }
    return false;
}

function ttn_lh_merge_transmissions(array $events): array {
    $ids  = array_map('strtoupper', array_map('strval',
            defined('TTN_LH_BRIDGE_IDS') ? TTN_LH_BRIDGE_IDS : ['W4BWW', '3147984']));
    $legs = defined('TTN_LH_BRIDGE_LEGS') ? TTN_LH_BRIDGE_LEGS : ['1800' => 'DMR', '1801' => 'P25'];
    $rwin = defined('TTN_LH_RELAY_WINDOW') ? (int)TTN_LH_RELAY_WINDOW : 90;
    $bwin = defined('TTN_LH_BRIDGE_WINDOW') ? (int)TTN_LH_BRIDGE_WINDOW : 5;

    $t = [];
    foreach ($events as $i => $e) {
        $t[$i] = strtotime($e['connected_at']);
    }
    $gone = [];
    $is_digital = fn($e) => $e['mode'] === 'DMR' || $e['mode'] === 'P25';

    // B: digital-side talkers first, so their own relays attach to them.
    foreach ($events as $i => &$d) {
        if (!$is_digital($d) || ttn_lh_is_bridge_row($d, $ids)) {
            continue;
        }
        $d['relayed_from'] = null;            // a talker is not a relay
        $d['relayed_via_link_node'] = null;
        $d['carried_to'] = [];
        foreach ($events as $j => $o) {
            if ($j === $i || isset($gone[$j])) {
                continue;
            }
            $dt = $t[$j] - $t[$i];
            // the AllStar keyup on this mode's bridge leg
            if ($o['mode'] === 'AllStar' && ($legs[$o['detail']] ?? null) === $d['mode'] && abs($dt) <= $bwin) {
                $gone[$j] = true;
                $d['carried_to'][] = 'AllStar';
                if (empty($d['duration_s']) && isset($o['duration_s'])) {
                    $d['duration_s'] = $o['duration_s'];
                }
            // its relay into the other digital mode (bridge identity)
            } elseif ($is_digital($o) && $o['mode'] !== $d['mode'] && $dt >= 0 && $dt <= $rwin
                      && ttn_lh_is_bridge_row($o, $ids)) {
                $gone[$j] = true;
                $d['carried_to'][] = $o['mode'];
            }
        }
        $d['carried_to'] = array_values(array_unique($d['carried_to']));
    }
    unset($d);

    // A / C: bridge-identity digital rows.
    foreach ($events as $j => $d) {
        if (isset($gone[$j]) || !$is_digital($d) || !ttn_lh_is_bridge_row($d, $ids)) {
            continue;
        }
        $best = null;
        foreach ($events as $i => $a) {
            if ($a['mode'] !== 'AllStar' || isset($gone[$i]) || isset($legs[$a['detail']])) {
                continue;
            }
            $dt = $t[$j] - $t[$i];
            if ($dt >= 0 && $dt <= $rwin && ($best === null || $t[$i] > $t[$best])) {
                $best = $i;
            }
        }
        if ($best !== null) {
            $events[$best]['relayed_to'][] = $d['mode'];
            $events[$best]['relayed_to'] = array_values(array_unique($events[$best]['relayed_to']));
            $gone[$j] = true;
        } else {
            $events[$j]['relay_unmatched'] = true;
        }
    }

    $out = [];
    foreach ($events as $i => $e) {
        if (!isset($gone[$i])) {
            $out[] = $e;
        }
    }
    return $out;
}

/** v20: POST JSON to the hub API (collector relay). null on failure. */
function ttn_lh_hub_post(string $path, array $body): ?array {
    if (!defined('TTN_LH_API_URL') || !TTN_LH_API_URL) {
        return null;
    }
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'timeout' => 5, 'ignore_errors' => true,
        'header' => "Content-Type: application/json\r\n" . ttn_lh_hub_auth_header(), 'content' => json_encode($body)]]);
    $r = @file_get_contents(rtrim(TTN_LH_API_URL, '/') . $path, false, $ctx);
    $d = $r === false ? null : json_decode($r, true);
    if (!is_array($d) || isset($d['error'])) {
        error_log('[collector] hub post failed: ' . substr((string)$r, 0, 200));
        return null;
    }
    return $d;
}

/**
 * v16: start time of the hub's earliest session in this window, any node
 * (before the public filter), as 'Y-m-d H:i:s'. ptt_log fills the AllStar
 * history before this. When the hub has no sessions in the window at all,
 * returns 'now' so ptt_log covers the whole window. Same memoized
 * /v1/sessions call ttn_lh_hub_allstar_events() already made -- no extra
 * request.
 */
function ttn_lh_hub_first_start(string $since): ?string {
    $hub = ttn_lh_hub_get('/v1/sessions', ['since' => strtotime($since), 'limit' => 20000]);
    if ($hub === null || !isset($hub['sessions'])) {
        return null;
    }
    if (!$hub['sessions']) {
        return date('Y-m-d H:i:s');
    }
    return min(array_column($hub['sessions'], 'start'));
}

/**
 * sys_asl rows for a set of node numbers, keyed by asl_number. Same
 * public/active rule the ptt_log query applies (v7): a direct link with
 * no public+active sys_asl row is not shown on the public feed.
 */
function ttn_lh_sys_asl_map(array $nodes): array {
    $nodes = array_values(array_unique(array_filter($nodes, 'strlen')));
    if (!$nodes) {
        return [];
    }
    $in = implode(',', array_fill(0, count($nodes), '?'));
    $map = [];
    try {
        foreach (db_rows("SELECT asl_number, callsign, location_note, visibility, is_active
                          FROM sys_asl WHERE asl_number IN ($in)", $nodes) as $r) {
            $map[$r['asl_number']] = $r;
        }
    } catch (\Throwable $e) {
        error_log('[lastheard] sys_asl lookup for hub rows failed: ' . $e->getMessage());
    }
    return $map;
}

/**
 * Hub sessions -> the same event shape ttn_lastheard_events() already
 * returns for AllStar, plus: duration_s, group, group_label,
 * group_confidence, behind_count, via_label. disconnected_at is now real
 * (the unkey time). For a gateway link such as 40245, the hub's tags say
 * credit_owner = no, so the link owner's callsign (WA4ADT) is NOT shown
 * as the talker -- the row names the group instead. Returns null when
 * the hub API is off/unreachable (caller falls back to ptt_log).
 */
function ttn_lh_hub_allstar_events(string $since): ?array {
    $hub = ttn_lh_hub_get('/v1/sessions', ['since' => strtotime($since), 'limit' => 20000]);
    if ($hub === null || !isset($hub['sessions'])) {
        return null;
    }
    $asl = ttn_lh_sys_asl_map(array_column($hub['sessions'], 'via_node'));
    $out = [];
    foreach ($hub['sessions'] as $s) {
        $a = $asl[$s['via_node']] ?? null;
        // v14: an IAX client (DVSwitch Mobile etc.) is listed by the name
        // the user typed, never a node number, and has no sys_asl row. It's
        // a person connecting to the public hub -- normal last-heard data --
        // so it passes; numbered nodes keep the v7 public+active rule.
        $is_iax = ($s['talker_source'] ?? null) === 'iax';
        if (!$is_iax && (!$a || $a['visibility'] !== 'public' || (int)$a['is_active'] !== 1)) {
            continue;
        }
        // v14: who actually keyed, when the hub can know it -- an EchoLink
        // caller recovered from node 1900's own link list, or an IAX
        // client's name. Beats the link owner's callsign every time.
        $owner = ($a && $s['credit_owner']) ? $a['callsign'] : null;
        $talker = $s['talker_call'] ?? null;
        // v17: a linked non-TTN node (40245) shows as its own call + number,
        // "WA4ADT 40245 (link)" -- link_owner, rendered by lastheard.php.
        $link_owner = (!$s['credit_owner'] && ($s['group'] ?? 'ttn') !== 'ttn' && !$talker)
            ? ($a['callsign'] ?? null) : null;
        $vi = $s['via_info'] ?? null;   // hub astdb: ECR-style Description
        $out[] = [
            'mode' => 'AllStar',
            'callsign' => $talker ?: $owner,
            'talker_source' => $talker ? ($s['talker_source'] ?? null) : null,
            'talker_node' => $s['talker'] ?? null,
            'detail' => $s['via_node'],
            'location' => ($a['location_note'] ?? null) ?: ($vi ? trim(($vi['desc'] ?? '') . ' ' . ($vi['loc'] ?? '')) ?: null : null),
            'connected_at' => $s['start'],
            'disconnected_at' => $s['end'],
            'src_id' => null,
            'duration_s' => $s['duration_s'],
            'group' => $s['group'],
            'group_label' => $s['group_label'],
            'group_confidence' => $s['group_confidence'],
            'behind_count' => $s['behind_count'],
            'via_label' => $s['via_label'],
            'link_owner' => $link_owner,
            'hub_id' => $s['id'] ?? null,     // v19: drill-down looks the session up by this
            'lh_source' => 'hub',
        ];
    }
    return $out;
}

/** v19: a Last Heard row's identity -- notes and corrections hang off this. */
function ttn_lh_event_key(array $e): string {
    return ($e['mode'] ?? '') . '|' . ($e['detail'] ?? '') . '|' . ($e['connected_at'] ?? '');
}

/**
 * v19: apply active corrections (lh_annotation, kind=correction) to the
 * feed -- public and signed-in alike, since a correction fixes the record.
 * Missing table = no-op. Adds event_key to every row and, for viewers
 * with row_drilldown, note_count.
 */
function ttn_lh_apply_annotations(array &$events, bool $with_counts): void {
    $corr = [];
    $notes = [];
    try {
        foreach (db_rows("SELECT event_key, field, value FROM lh_annotation
                          WHERE kind = 'correction' AND active = 1 ORDER BY id") as $r) {
            $corr[$r['event_key']][$r['field']] = $r['value'];
        }
        if ($with_counts) {
            foreach (db_rows("SELECT event_key, COUNT(*) n FROM lh_annotation WHERE kind = 'note' GROUP BY event_key") as $r) {
                $notes[$r['event_key']] = (int)$r['n'];
            }
        }
    } catch (\Throwable $ex) {
        // table not created yet -- nothing to apply
    }
    foreach ($events as &$e) {
        $k = ttn_lh_event_key($e);
        $e['event_key'] = $k;
        if (isset($corr[$k]['callsign'])) {
            $e['callsign'] = $corr[$k]['callsign'];
            $e['link_owner'] = null;
            $e['corrected'] = true;
        }
        if ($with_counts && isset($notes[$k])) {
            $e['note_count'] = $notes[$k];
        }
    }
    unset($e);
}

function ttn_is_link_node_callsign(?string $callsign): bool {
    return $callsign !== null && preg_match('/-L$/', trim($callsign)) === 1;
}

function ttn_lastheard_events(int $days): array {
    $since = date('Y-m-d H:i:s', strtotime("-{$days} days"));
    $events = [];

    // v7: sourced from ptt_log, not conn_log -- see file header. Three
    // things that don't carry over unchanged from the conn_log version,
    // flagged rather than silently handled:
    //
    // 1. system_id semantics differ between the two tables and must NOT
    //    be filtered the same way. conn_log.system_id is hardcoded to
    //    the HUB's own system_id on every row (ttn-logger-allstar.php's
    //    $hub_system_id = 8, confirmed against its live source), so
    //    "WHERE system_id = TTN_HUB_SYSTEM_ID" there really just meant
    //    "give me AllStar connect events." ptt_log.system_id is the
    //    opposite: it's the KEYING node's own resolved system_id
    //    (confirmed empirically -- node 40245 writes system_id=10, node
    //    450331 writes system_id=13, neither is 8). Filtering ptt_log by
    //    TTN_HUB_SYSTEM_ID would keep almost nothing. There's currently
    //    only one PTT listener deployed (watching node 65392 on VM700),
    //    so every ptt_log row is already implicitly hub-scoped by
    //    construction -- no system_id filter is applied here at all.
    //
    // 2. Only 'key' rows are pulled, not 'unkey'. ptt_log stores both
    //    halves of every transmission as separate rows; each 'key' row
    //    IS one last-heard event by itself, matching how every other
    //    mode's row here already represents a single discrete event,
    //    not a duration. disconnected_at is set to null for every row
    //    from this source -- a keyup is a point-in-time event, not a
    //    connection with an end time, and ECR's own reference UI (the
    //    concrete UX target for this page) doesn't show one either.
    //    Live "still transmitting" state is a separate question already
    //    handled by ttn_lastheard_currently_keyed(), not per-row here --
    //    and as of v7 that function still reads sys_telemetry, NOT
    //    ptt_log (confirmed by reading its real source; an earlier
    //    guess that it might already be ptt_log-aware, based on its
    //    last_checked timestamp coincidentally landing in tonight's
    //    testing window, was wrong -- worth a separate fix, not done
    //    here since it wasn't part of what was asked).
    //
    // 3. callsign/location aren't columns on ptt_log itself (it only
    //    has system_id/asl_number/direction/event_time) -- pulled via
    //    an INNER JOIN on sys_asl.asl_number, the same lookup key
    //    ptt-event-receive.php already uses to resolve system_id on
    //    write (confirmed live schema: sys_asl has callsign,
    //    location_note, visibility, is_active among its columns).
    //    Two extra join conditions are a deliberate new addition, not
    //    something conn_log's query ever needed: visibility = 'public'
    //    and is_active = 1. conn_log had no visibility concept at all
    //    (it's not joined to sys_asl), so this is the first time a
    //    private/operator-only or retired sys_asl entry could leak into
    //    the fully-public last-heard feed (this file's own header, and
    //    technical-learnings.md: last-heard is public and never gated
    //    except the 3-day window). Using INNER JOIN + WHERE here (not a
    //    LEFT JOIN with a nullable filter, which would still leak the
    //    bare event minus the callsign) keeps that rule intact.
    //    Flagging this as a judgment call made without asking first: if
    //    a node's activity should show even when ttn_private or
    //    operator_private, this filter needs loosening. Also note
    //    sys_asl.location_note is an admin-entered site note (e.g. "New
    //    Market, TN -- TNONE" for node 450331), a different source than
    //    conn_log.location's free text captured live off the
    //    connectlog line -- close enough for this feed, but the
    //    displayed text may look different than before for some nodes
    //    (e.g. node 40245/WA4ADT has no location_note set at all yet).
    // v13: hub SQLite sessions first; the ptt_log block below only runs
    // when the hub API is off or unreachable.
    $hub_allstar = ttn_lh_hub_allstar_events($since);
    // v16 (2026-12-13 22:45): HYBRID. The hub logger only has data from the
    // moment it was installed, so switching the source wholesale emptied the
    // AllStar history and stranded every earlier DMR/P25 relay as "origin not
    // shown" (419 of them on day one). Now: hub sessions from the hub's
    // earliest keyup in this window onward; ptt_log for everything before
    // that. With no hub keyups yet, it is 100% ptt_log, same as before.
    $ptt_until = null;
    if ($hub_allstar !== null) {
        $events = array_merge($events, $hub_allstar);
        $ptt_until = ttn_lh_hub_first_start($since);   // 'Y-m-d H:i:s' or null
    }
    if ($hub_allstar === null || $ptt_until !== null) try {
        $rows = db_rows("
            SELECT p.asl_number AS node, a.callsign AS callsign, a.location_note AS location,
                   p.event_time AS connected_at
            FROM ptt_log p
            INNER JOIN sys_asl a ON a.asl_number = p.asl_number
            WHERE p.direction = 'key' AND p.event_time >= ?
              AND a.visibility = 'public' AND a.is_active = 1
            ORDER BY p.event_time DESC
        ", [$since]);
        foreach ($rows as $r) {
            if ($ptt_until !== null && $r['connected_at'] >= $ptt_until) {
                continue;   // v16: the hub covers this stretch
            }
            $events[] = [
                'mode' => 'AllStar', 'callsign' => $r['callsign'], 'detail' => $r['node'],
                'location' => $r['location'] ?: null,
                'connected_at' => $r['connected_at'], 'disconnected_at' => null,
                'src_id' => null, // AllStar has no separate radio-ID concept -- node IS the identity
            ];
        }
    } catch (\Throwable $e) {
        error_log('[lastheard] AllStar query failed (check ptt_log/sys_asl column names): ' . $e->getMessage());
    }

    // Same connection as db_row()/db_rows() already has open, fully
    // qualified against ttn_topology -- no second connection/credentials
    // file. Requires the SELECT grant on ttn_topology Bobby put on this
    // connection's DB user.
    foreach (['DMR' => 'ttn_topology.dmr_conn_log', 'P25' => 'ttn_topology.p25_conn_log'] as $mode => $table) {
        try {
            $rows = db_rows("
                SELECT src_id, callsign, talkgroup, connected_at, disconnected_at
                FROM {$table}
                WHERE system_id = ? AND connected_at >= ?
                ORDER BY connected_at DESC
            ", [TTN_HUB_SYSTEM_ID, $since]);
            foreach ($rows as $r) {
                $events[] = [
                    'mode' => $mode, 'callsign' => $r['callsign'], 'detail' => $r['talkgroup'],
                    'connected_at' => $r['connected_at'], 'disconnected_at' => $r['disconnected_at'],
                    // src_id was already in the SELECT above but was never
                    // carried into the event array before this round -- a
                    // real gap, not a stylistic gap: radioid.net enrichment
                    // below needs this and had nothing to key off of.
                    'src_id' => $r['src_id'] ?? null,
                ];
            }
        } catch (\Throwable $e) {
            error_log("[lastheard] {$mode} query failed (check ttn_topology grant on this connection's DB user): " . $e->getMessage());
        }
    }

    // v11 (2026-09-26, later same day): confirmed live -- node 40245
    // wrote 3+ exact-duplicate AllStar 'key' rows during one busy
    // multi-minute stretch (identical asl_number AND identical
    // event_time to the second, e.g. two separate rows both at
    // 21:27:48 and two more both at 21:28:38), and one of those
    // duplicate keyups produced a duplicate P25 relay row too:
    // p25_conn_log itself had two rows both connected_at=21:29:41 -- one
    // a real 5-second transmission (disconnected_at 21:29:46), the
    // other a spurious 0-duration row (disconnected_at 21:29:41, same
    // second it began). Per Bobby: a real distinct human keyup does not
    // land on the identical second as another one -- that's a
    // write-side double-insert, not real traffic, the same tied-
    // event_time phenomenon ttn_lastheard_currently_keyed() already had
    // to dedupe for this exact node, just never applied here too.
    // Deduped by (mode, detail, connected_at) -- same node/talkgroup,
    // same displayed second -- keeping whichever copy has the later/
    // longer disconnected_at (the real transmission in the confirmed
    // P25 case above; AllStar carries no disconnected_at to prefer by,
    // so either duplicate is kept arbitrarily since they're otherwise
    // identical). This is a DISPLAY-layer fix only -- the write-side
    // cause (most likely ttn-ptt-listener.php on VM700 for AllStar, and
    // MMDVM_Bridge's own P25 log for the p25_conn_log case) lives on a
    // host/deploy path this session hasn't touched yet and needs its
    // own fix separately -- see chat.
    $dedup_seen = [];
    foreach ($events as $e) {
        $key = $e['mode'] . '|' . $e['detail'] . '|' . $e['connected_at'];
        if (!isset($dedup_seen[$key])
            || ($e['disconnected_at'] ?? '') > ($dedup_seen[$key]['disconnected_at'] ?? '')) {
            $dedup_seen[$key] = $e;
        }
    }
    $events = array_values($dedup_seen);

    // v10 (2026-09-26, later same day): DMR/P25 rows tagged with the
    // AllStar keyup that triggered them, when one exists shortly before.
    // Confirmed against a full day's real data this session (63 of 65
    // DMR/P25 pairs had an AllStar 'key' event 0-63s earlier) that these
    // are a REAL, event-triggered relay through the DVSwitch bridge --
    // NOT an independent heartbeat: a ~1h47m AllStar-quiet stretch that
    // same day had zero DMR/P25 rows at all, which a fixed-interval timer
    // would have fired through dozens of times. Delay is consistently
    // ~62-63s when the triggering AllStar event is isolated, collapsing
    // to near-zero during rapid bursts -- the signature of a real audio
    // pipeline's baseline hang time being absorbed once already primed by
    // nearby traffic, not a periodic echo. Per Bobby's own root-node
    // principle (already applied to the currently-keyed box this
    // session): a relayed leg is the SAME event as its origin, not an
    // independent origination, and the feed needs to say so instead of
    // showing three unrelated-looking rows for one real keyup.
    //
    // 90s window (comfortably above the observed ~62-63s ceiling).
    // Attributes to the MOST RECENT preceding AllStar event within that
    // window, not the first -- during a burst of several closely-spaced
    // AllStar keys before one relay pair, the relay reflects whatever was
    // most recently on the air, not the start of the burst. A DMR/P25
    // event with no AllStar event in its window gets no tag at all --
    // confirmed live that this happens for real (2 of 65 pairs today, both
    // before any AllStar activity that day), and forcing an attribution
    // there would fabricate a link that isn't there.
    // v12: a link-type node (ttn_is_link_node_callsign()) is excluded
    // from the public AllStar query above by the visibility/is_active
    // filter -- confirmed live that node 1900 ("W4BWW-L") required a
    // raw, filter-free query to find at all, meaning $events never
    // carried its key events and the tagging loop below could only ever
    // fall back to whichever OTHER AllStar node (e.g. 450331) happened
    // to be nearby in time -- silently misattributing a relay actually
    // triggered by the EchoLink leg to that node's owner instead. This
    // unconditional query exists ONLY to feed relay-attribution timing
    // below; it deliberately does not add rows to $events (a link node's
    // own key events aren't shown as their own feed row here -- out of
    // scope for tonight's fix, see chat).
    $link_node_times = [];
    try {
        $link_rows = db_rows("
            SELECT p.asl_number AS node, a.callsign AS callsign, p.event_time AS connected_at
            FROM ptt_log p
            INNER JOIN sys_asl a ON a.asl_number = p.asl_number
            WHERE p.direction = 'key' AND p.event_time >= ? AND a.callsign LIKE '%-L'
            ORDER BY p.event_time DESC
        ", [$since]);
        foreach ($link_rows as $r) {
            if (ttn_is_link_node_callsign($r['callsign'])) {
                $link_node_times[] = ['t' => strtotime($r['connected_at']), 'node' => $r['node']];
            }
        }
    } catch (\Throwable $e) {
        error_log('[lastheard] link-node relay-timing query failed: ' . $e->getMessage());
    }

    $allstar_times = [];
    foreach ($events as $e) {
        if ($e['mode'] === 'AllStar') {
            $allstar_times[] = [
                't' => strtotime($e['connected_at']),
                'node' => $e['detail'],
                // Defensive -- if a link node's row ever does pass the
                // public/active filter above and lands in $events
                // directly, it still gets the same treatment.
                'is_link_node' => ttn_is_link_node_callsign($e['callsign']),
            ];
        }
    }
    foreach ($link_node_times as $l) {
        $allstar_times[] = ['t' => $l['t'], 'node' => $l['node'], 'is_link_node' => true];
    }
    foreach ($events as &$e) {
        if ($e['mode'] !== 'DMR' && $e['mode'] !== 'P25') {
            continue;
        }
        $et = strtotime($e['connected_at']);
        $best = null;
        foreach ($allstar_times as $a) {
            if ($a['t'] <= $et && ($et - $a['t']) <= 90) {
                if ($best === null || $a['t'] > $best['t']) {
                    $best = $a;
                }
            }
        }
        if ($best === null) {
            $e['relayed_from'] = null;
            $e['relayed_via_link_node'] = null;
        } elseif ($best['is_link_node']) {
            // v12: the actual trigger was a link node (e.g. Bobby's own
            // EchoLink proxy, node 1900) -- crediting this to whichever
            // real AllStar node happens to be nearby in time would
            // misattribute the OTHER station's half of a relayed
            // conversation to that node's owner (the confirmed incident
            // this round -- see file header). Tagged separately so the
            // display can say "remote station unknown" instead of naming
            // anyone.
            $e['relayed_from'] = null;
            $e['relayed_via_link_node'] = $best['node'];
        } else {
            $e['relayed_from'] = $best['node'];
            $e['relayed_via_link_node'] = null;
        }
    }
    unset($e);

    // v17: ptt_log rows from before the hub's first keyup get the same
    // "CALL NODE (link)" treatment for nodes the hub tags as non-TTN links.
    $link_meta = [];
    foreach ($events as $e) {
        if (($e['lh_source'] ?? '') === 'hub' && !empty($e['link_owner'])) {
            $link_meta[$e['detail']] = $e;
        }
    }
    foreach ($events as &$e) {
        if ($e['mode'] === 'AllStar' && ($e['lh_source'] ?? '') !== 'hub' && isset($link_meta[$e['detail']])) {
            $m = $link_meta[$e['detail']];
            $e['link_owner'] = $e['callsign'] ?: $m['link_owner'];
            $e['callsign'] = null;
            foreach (['via_label', 'group', 'group_label', 'group_confidence'] as $k) {
                $e[$k] = $m[$k];
            }
        }
    }
    unset($e);

    // v15: one transmission = one entry (folds bridge relays / carries).
    $events = ttn_lh_merge_transmissions($events);

    ttn_lastheard_enrich_events($events);

    usort($events, fn($a, $b) => strcmp($b['connected_at'], $a['connected_at']));
    return $events;
}

/**
 * Per-row enrichment -- the actual call sites that were missing
 * entirely before this round. Modifies $events in place, adding an
 * `enrich` sub-array to each event (namespaced by source, since
 * radioid.net and QRZ can both return a `name` for the same callsign
 * and collapsing them into one field would hide which source said
 * what) and filling `callsign` only when conn_log/dmr_conn_log/
 * p25_conn_log's own value was empty -- locally-logged data always
 * wins over anything fetched here.
 *
 * Deliberately NOT wired here, with reasons (see TTN_TodoList for the
 * fuller writeup):
 * - EchoLink (ttn_enrich_echolink_callsign): the "which rows are
 *   EchoLink" question this was blocked on is now settled --
 *   ttn_is_link_node_callsign() (v12) identifies a link node by its
 *   sys_asl "-L" callsign suffix, and both the currently-keyed box and
 *   relay-attribution tagging use it. Still NOT wired here: this
 *   registry lookup answers "who is node 1900 registered to" (Bobby),
 *   never "who is occupying it right now" (the actual EchoLink caller)
 *   -- the confirmed incident this round was specifically that those
 *   two are different, so calling this function here would just
 *   re-introduce the same misattribution in enrichment form. Real
 *   per-occupant attribution needs Asterisk/app_rpt's own live EchoLink
 *   connection tracking, not this validation/registry endpoint.
 * - DVRef (ttn_enrich_dvref_p25_reflector): answers "which network does
 *   this designator route to," not "who transmitted this" -- it's
 *   page-level context (TTN's P25 gateway routes to reflector 276),
 *   not a per-row field. Worth adding as a one-time banner on this
 *   page, but that's a different, smaller addition from row
 *   enrichment and wasn't asked for here.
 * - radioid.net is explicitly DMR-only, never applied to P25 rows even
 *   though p25_conn_log also has a src_id column -- DMR and P25 radio
 *   IDs are different numeric namespaces, and a numeric-only match
 *   against the wrong database would attach a confident-looking but
 *   possibly wrong identity, which is worse than showing nothing.
 */
function ttn_lastheard_enrich_events(array &$events): void {
    foreach ($events as &$e) {
        $e['enrich'] = [];

        if ($e['mode'] === 'AllStar' && empty($e['callsign']) && function_exists('ttn_enrich_allstarlink_node')) {
            // Fallback only, per enrich-allstarlink.php's own scope note
            // -- only reached at all because conn_log's own callsign was
            // empty for this row.
            try {
                $a = ttn_enrich_allstarlink_node((string)$e['detail']);
                if ($a) {
                    if (!empty($a['callsign'])) {
                        $e['callsign'] = $a['callsign'];
                    }
                    $e['enrich']['allstarlink'] = [
                        'freq'  => $a['freq'] ?? null,
                        'ctcss' => $a['ctcss'] ?? null,
                    ];
                }
            } catch (\Throwable $ex) {
                error_log('[lastheard] allstarlink enrichment failed: ' . $ex->getMessage());
            }
        }

        // v18 ("who keyed"): inbound DMR/P25 rows from the CT711 voice-header
        // parser carry the talker's callsign (or a bare numeric DMR ID when
        // MMDVM_Bridge couldn't resolve it). Resolve via the LOCAL RadioID
        // index: numeric -> callsign; callsign -> name/city. The bridge's own
        // identity (W4BWW / 3147984) is never enriched.
        $gw = defined('TTN_DMR_GATEWAY_ID') ? (string)TTN_DMR_GATEWAY_ID : '3147984';
        if (($e['mode'] === 'DMR' || $e['mode'] === 'P25') && function_exists('ttn_radioid_lookup_by_id')
            && (string)($e['src_id'] ?? '') !== $gw) {
            try {
                $cs = trim((string)($e['callsign'] ?? ''));
                $ri = null;
                if ($e['mode'] === 'DMR' && ctype_digit($cs) && $cs !== $gw) {
                    $ri = ttn_radioid_lookup_by_id($cs);          // unresolved DMR ID
                    if ($ri && !empty($ri['callsign'])) {
                        $e['src_id'] = $e['src_id'] ?: $cs;
                        $e['callsign'] = $ri['callsign'];
                    }
                } elseif ($cs !== '' && !ctype_digit($cs) && empty($e['src_id'])
                          && function_exists('ttn_enrich_radioid_by_callsign')) {
                    $recs = ttn_enrich_radioid_by_callsign($cs);   // callsign -> name/city
                    $ri = $recs[0] ?? null;
                }
                if ($ri) {
                    $e['enrich']['radioid'] = [
                        'name'  => $ri['name'] ?: null,
                        'city'  => $ri['city'] ?: null,
                        'state' => $ri['state'] ?: null,
                    ];
                }
            } catch (\Throwable $ex) {
                error_log('[lastheard] radioid callsign enrichment failed: ' . $ex->getMessage());
            }
        }

        if ($e['mode'] === 'DMR' && !empty($e['src_id']) && empty($e['enrich']['radioid'])
            && (string)$e['src_id'] !== $gw && function_exists('ttn_enrich_radioid_user')) {
            try {
                $ri = ttn_enrich_radioid_user((string)$e['src_id']);
                if ($ri) {
                    if (empty($e['callsign']) && !empty($ri['callsign'])) {
                        $e['callsign'] = $ri['callsign'];
                    }
                    $e['enrich']['radioid'] = [
                        'name'  => $ri['name'] ?: null,
                        'city'  => $ri['city'] ?: null,
                        'state' => $ri['state'] ?: null,
                    ];
                }
            } catch (\Throwable $ex) {
                error_log('[lastheard] radioid enrichment failed: ' . $ex->getMessage());
            }
        }

        // v21 (2026-12-14): QRZ name/location from the local cache, for
        // signed-in viewers only (QRZ data isn't for republishing on the
        // public page). Only when radioid.net didn't already name them.
        if (empty($e['enrich']['radioid']['name']) && !empty($e['callsign'])
            && function_exists('ttn_qrz_cached') && function_exists('ttn_lh_can') && ttn_lh_can('qrz')) {
            try {
                $q = ttn_qrz_cached((string)$e['callsign'], false);   // fix #10: cache only; ttn-qrz-warm.timer fills it
                if ($q) {
                    $e['enrich']['qrz'] = $q;
                }
            } catch (\Throwable $ex) {
                error_log('[lastheard] qrz enrichment failed: ' . $ex->getMessage());
            }
        }
    }
    unset($e);
}

function ttn_lastheard_currently_keyed(): array {
    $keyed = ['AllStar' => [], 'DMR' => [], 'P25' => []];

    // v13: hub's open sessions first (already stale-filtered hub-side,
    // keyed_stale_s = 300, same 5-minute rule as below).
    $hub = ttn_lh_hub_get('/v1/keyed');
    if ($hub !== null && isset($hub['keyed'])) {
        $asl = ttn_lh_sys_asl_map(array_column($hub['keyed'], 'via_node'));
        foreach ($hub['keyed'] as $k) {
            $a = $asl[$k['via_node']] ?? null;
            $is_link = !$k['credit_owner'] || ttn_is_link_node_callsign($a['callsign'] ?? null);
            $talker = $k['talker_call'] ?? null;   // v14: EchoLink caller / IAX name
            // v17: linked non-TTN node -> "WA4ADT 40245 (link)", no caveat text
            $ext_link = !$talker && !$k['credit_owner'] && ($k['group'] ?? 'ttn') !== 'ttn';
            $keyed['AllStar'][] = [
                'asl_number'   => $k['via_node'],
                'callsign'     => $talker ?: ($is_link ? null : ($a['callsign'] ?? null)),
                'talker_source'=> $talker ? ($k['talker_source'] ?? null) : null,
                'since'        => $k['start'],
                'is_link_node' => $is_link && !$talker && !$ext_link,
                'link_owner'   => $ext_link ? ($a['callsign'] ?? null) : null,
            ];
        }
    }

    // v9 (2026-09-26, later same day): confirmed live -- node 40245 had a
    // 'key' row from ~23 minutes earlier with no matching 'unkey' ever
    // logged (a missed end event, exactly the case `stale` already exists
    // to detect), and it was rendering as "currently keyed" in the
    // AllStar box the entire time, indistinguishable from a real
    // transmission except for a small "(stale?)" label. Per Bobby's
    // ECR-parity ask -- one box per REAL keyup -- a stale entry like this
    // isn't a real keyup at all, it's known-likely-wrong data, so `stale`
    // now excludes a row from the returned list instead of just labeling
    // it in place. This was very likely the real explanation for "5 nodes
    // keyed at once" off a single real transmission: several unrelated
    // missed-end-event ghosts (any node with a never-closed 'key' row,
    // for whatever earlier reason) rendering alongside one real live
    // keyup in the same box, not an AllStar linking/relay-chain issue --
    // confirmed by ptt_log itself showing only the single real node
    // (450331) during two live test keyups tonight, with 40245's stale
    // ghost the only other entry the old code would have shown alongside
    // it. Applied to all three modes for the same reason -- DMR/P25's
    // open-row query has the identical missed-disconnect-event gap.
    // NOTE: this is a display filter only, not a data fix -- 40245's
    // stale ptt_log row (and any others like it) stays in the table and
    // will simply stop being surfaced once this deploys; no DELETE
    // needed for this to take effect, though the row itself remains if a
    // later audit of ptt_log's write-side ever wants to know it happened.
    //
    // v8: switched from sys_telemetry (is_online -- "is the node's AMI
    // connection up at all") to ptt_log (is someone actually
    // transmitting right now) -- these are genuinely different
    // questions, and is_online was never the right signal for a
    // "currently keyed" indicator, just the closest thing available
    // before ptt_log existed. "Currently keyed" here means: for a given
    // asl_number, its own most recent ptt_log row is 'key' with no later
    // 'unkey' -- found via a per-asl_number MAX(event_time) join rather
    // than a correlated subquery, same latest-row-per-group pattern as
    // any other grouped-latest query. Returned as a list, not a single
    // object -- unlike sys_telemetry (one hub-wide row), ptt_log tracks
    // each watched node individually, and more than one could show as
    // still-keyed at once (e.g. a brief AMI doubling), which a single
    // object couldn't represent honestly. Mirrors DMR/P25's existing
    // list shape and stale-after-5-minutes convention below, for the
    // same reason: a 'key' with no 'unkey' seen in a long time is more
    // likely a missed end event than someone still transmitting.
    // sys_asl LEFT JOIN (not INNER) deliberately -- an unresolved
    // asl_number should still show as keyed, just without a callsign,
    // rather than silently vanishing from the box.
    if ($hub === null) try {
        $rows = db_rows("
            SELECT p.asl_number, a.callsign, p.event_time AS since
            FROM ptt_log p
            INNER JOIN (
                SELECT asl_number, MAX(event_time) AS max_time
                FROM ptt_log
                GROUP BY asl_number
            ) latest ON latest.asl_number = p.asl_number AND latest.max_time = p.event_time
            LEFT JOIN sys_asl a ON a.asl_number = p.asl_number
            WHERE p.direction = 'key'
        ");
        $seen = [];
        foreach ($rows as $r) {
            // A tied event_time for the same asl_number (confirmed to
            // happen for real tonight -- node 40245 logged several
            // identical-second rows) would otherwise join-match more
            // than once here and list the same node twice. Keep the
            // first, skip the rest, rather than relying on GROUP BY
            // behavior that depends on this server's sql_mode.
            if (isset($seen[$r['asl_number']])) {
                continue;
            }
            $seen[$r['asl_number']] = true;
            // v9: a stale (>5min, no matching unkey) row is a missed end
            // event, not a real live keyup -- excluded entirely rather
            // than shown with just a cosmetic label. See this function's
            // v9 comment above for the incident that surfaced this.
            if ((time() - strtotime($r['since'])) > 300) {
                continue;
            }
            // v12: a link-type node (callsign ending "-L") is never shown
            // as its registered owner here -- confirmed live this was
            // exactly the incident: node 1900/"W4BWW-L" rendering
            // "currently keyed" as Bobby mid-QSO with a real EchoLink
            // caller, when the live occupant was the OTHER station. See
            // ttn_is_link_node_callsign()'s comment above.
            $is_link = ttn_is_link_node_callsign($r['callsign']);
            $keyed['AllStar'][] = [
                'asl_number'   => $r['asl_number'],
                'callsign'     => $is_link ? null : ($r['callsign'] ?: null),
                'since'        => $r['since'],
                'is_link_node' => $is_link,
                // No 'stale' key -- every remaining row is already <5min
                // old (older ones were filtered above), and lastheard.php's
                // renderKeyed() treats a missing/falsy r.stale the same as
                // an explicit false, so no client-side change is needed.
            ];
        }
    } catch (\Throwable $e) {
        error_log('[lastheard] AllStar ptt_log currently-keyed query failed (check ptt_log/sys_asl column names): ' . $e->getMessage());
    }

    // disconnected_at IS NULL is a "no end event seen yet" proxy, not a
    // real live signal -- DMR/P25 have no live query interface, same
    // reason the logger tails a log file instead of polling. v9: same
    // change as AllStar above -- a row open >5min is a missed disconnect
    // event, not a real live one, so it's excluded here rather than shown
    // with a "(stale?)" label. See ttn_lastheard_currently_keyed()'s v9
    // comment for the incident that motivated this across all three modes.
    foreach (['DMR' => 'ttn_topology.dmr_conn_log', 'P25' => 'ttn_topology.p25_conn_log'] as $mode => $table) {
        try {
            $open = db_rows("
                SELECT src_id, callsign, talkgroup, connected_at FROM {$table}
                WHERE system_id = ? AND disconnected_at IS NULL
                ORDER BY connected_at DESC
            ", [TTN_HUB_SYSTEM_ID]);
            $bridge_ids = array_map('strtoupper', array_map('strval',
                defined('TTN_LH_BRIDGE_IDS') ? TTN_LH_BRIDGE_IDS : ['W4BWW', '3147984']));
            foreach ($open as $o) {
                if ((time() - strtotime($o['connected_at'])) > 300) {
                    continue;
                }
                // v15: the bridge passing an AllStar keyup on is not a
                // separate live talker -- the AllStar box already shows it.
                if (ttn_lh_is_bridge_row(['src_id' => $o['src_id'] ?? null, 'callsign' => $o['callsign'],
                                          'detail' => $o['talkgroup']], $bridge_ids)) {
                    continue;
                }
                $keyed[$mode][] = [
                    'callsign'  => $o['callsign'],
                    'talkgroup' => $o['talkgroup'],
                    'since'     => $o['connected_at'],
                ];
            }
        } catch (\Throwable $e) {
            error_log("[lastheard] {$mode} open-row query failed: " . $e->getMessage());
        }
    }

    return $keyed;
}

/**
 * v13: per-group keyup counts / talk minutes from the hub, for the
 * logged-in rollup panel. null when the hub API is off.
 */
function ttn_lastheard_rollup(string $period = 'day', int $days = 7): ?array {
    $r = ttn_lh_hub_get('/v1/rollup', ['period' => $period === 'week' ? 'week' : 'day',
                                        'since' => time() - $days * 86400]);
    return $r['rows'] ?? null;
}
