<?php
/**
 * TTN Last-Heard -- public page
 * LOCATION (proposed): portal/lastheard.php
 *
 * v3: initial server-side render now calls the same
 * includes/lastheard-query.php functions api/lastheard-feed.php uses,
 * instead of a second, separately-written copy of the queries -- that
 * duplication is what let the page and the feed drift apart between
 * the v1 and v2 rounds this session.
 *
 * v4: bootstrap fixed per Bobby's live grep-confirmation --
 * ttn_config.php is at the absolute path /etc/ttn_config.php, not a
 * relative includes/ path, and db_row()/db_rows() live in a separate
 * TTN_INCLUDES/db.php that index.php/diag.php require right after
 * ttn_config.php -- that require was missing entirely before now,
 * which would have been an undefined-function fatal on every db_row()
 * call, not graceful degradation. header.php/footer.php's TTN_INCLUDES
 * paths were already correct -- also confirmed live, no change needed.
 *
 * v5: conn_log and sys_telemetry column names corrected against live
 * DESCRIBE output (in lastheard-query.php) -- conn_log now also
 * selects `location` for AllStar rows (part of the original design,
 * missing before); sys_telemetry's real columns are is_online/
 * last_keyed_at/recorded_at, not the is_keyed/status/updated_at
 * guessed earlier.
 *
 * v6: enrich-*.php modules actually wired in. Before this round, five
 * fully-built enrich-*.php files existed with no call site anywhere --
 * copying them onto CT713 alone would not have changed what this page
 * shows. ttn_lastheard_enrich_events() (in lastheard-query.php) is the
 * missing glue. The requires below are best-effort: each enrich-*.php
 * file is required only if it's actually present on disk, so this page
 * works whether zero, some, or all three are deployed -- each source
 * activates automatically the moment its file lands in includes/.
 *
 * v7: callsigns are now links out to QRZ (Bobby's ask, 2026-09-20) --
 * qrzLink() below, used everywhere a raw callsign was being interpolated
 * (feed rows + the DMR/P25 currently-keyed boxes). Points at
 * qrz.com/db/<CALLSIGN> -- QRZ's page there 200s and redirects to the
 * right listing (or a not-found state) regardless of case, so no local
 * validation of the callsign shape is attempted. Not applied to the
 * enrichSummary() name/location bits -- those aren't callsigns.
 *
 * v8: feed rewritten as a real table (Bobby's concrete reference,
 * 2026-09-20: ECR Hub Monitor, ecrhub.hamcolo.com/live/ -- Node#/Via/
 * Type/Timestamp(UTC)/Description, newest row on top, Node# and Via
 * both clickable). Adapted per-mode rather than copied verbatim, since
 * TTN carries three modes (AllStar/DMR/P25) against ECR's two
 * (AllStar/IRLP) -- see idLink() in the script below for exactly what
 * each mode's ID column links to and why, including which link targets
 * are confirmed-real vs. a deliberately conservative fallback where
 * they weren't confirmable this session. "Newest on top" needed no
 * change -- ttn_lastheard_events() already returns connected_at DESC.
 * Poll interval dropped 30000ms -> 5000ms to match the near-real-time
 * backend change proposed alongside this (see the separate systemd
 * daemon notes) -- if that backend change ISN'T deployed, this just
 * means more frequent polls of the same 5-minute-stale data, worth
 * reverting if so.
 *
 * v9 (2026-09-26, later same day): the 5s poll/fetch/re-render loop
 * below (refresh(), setInterval) was already live as of v8 -- this
 * round didn't build it from scratch, it hardened and extended it.
 * Two changes: (1) refresh()'s catch block was silent -- any real
 * failure (bad fetch path, a render-shape mismatch) left the page
 * frozen on its last good render with no visible signal at all,
 * indistinguishable from "nothing new happened"; now logs to the
 * console instead. (2) renderKeyed() updated to match
 * ttn_lastheard_currently_keyed()'s AllStar branch switching from
 * sys_telemetry to ptt_log (lastheard-query.php v8) -- AllStar's shape
 * changed from a single object-or-null to a list, so it now renders
 * through the same per-mode loop as DMR/P25 instead of being
 * special-cased. Fetch path (`/api/lastheard-feed.php`) and 5000ms
 * interval left unchanged -- both already confirmed correct against
 * the real deploy layout and the live API this same session.
 *
 * v10 (2026-09-26, later same day): DMR entries (feed table ID column
 * and the currently-keyed box) now link out to TGIF's own last-heard
 * page (tgif.network/lastheard.php) instead of the DVSwitch bridge
 * leg's AllStarLink node-info page (node 1800) -- Bobby's ask: TGIF is
 * TTN's confirmed actual DMR network, not BrandMeister, so DMR entries
 * should point at the network's own authoritative record, not TTN's
 * internal bridge plumbing. See idLink()'s comment below for why this
 * links to the bare page rather than a per-talkgroup deep link.
 *
 * v11 (2026-09-26, later same day): renderFeed()'s DMR/P25 rows now
 * show "Relayed from AllStar node <n>" when lastheard-query.php's
 * ttn_lastheard_events() (v10) tagged them with a `relayed_from` node --
 * confirmed live this session, against a full day's real data, that
 * these ARE a genuine event-triggered relay through the DVSwitch bridge
 * (not an independent heartbeat off the gateway's own link status), so
 * per Bobby's own root-node principle a relayed leg needs to say what
 * triggered it rather than sitting there looking like an unrelated,
 * independent origination.
 *
 * v12 (2026-09-26, later same day): a link-type AllStar node (EchoLink's
 * own "-L" registration suffix -- see lastheard-query.php's
 * ttn_is_link_node_callsign()) is never rendered under its registered
 * owner's callsign, in either renderKeyed() or renderFeed()'s relay
 * line. Confirmed live: node 1900 ("W4BWW-L", Bobby's own EchoLink link
 * node) was showing "currently keyed" as W4BWW, and relayed DMR/P25 rows
 * it actually triggered were showing "Relayed from AllStar node 450331"
 * -- both crediting Bobby for the other EchoLink station's half of a
 * real two-way QSO. renderKeyed() now shows "via EchoLink link node <n>
 * -- remote station unknown" for a flagged row (`is_link_node`), and
 * renderFeed() shows the same phrasing (no callsign, no link-out) when
 * a row carries `relayed_via_link_node` instead of `relayed_from`. This
 * is the interim display Bobby asked for while real per-occupant
 * attribution (Asterisk/app_rpt's own EchoLink connection tracking)
 * stays an open item.
 */

require_once '/etc/ttn_config.php';
require_once TTN_INCLUDES . '/db.php'; // defines db_row()/db_rows() -- confirmed via index.php/diag.php

// Best-effort enrichment sources -- deliberately NOT require_once,
// since a missing file must not fatal the page. Must load before
// lastheard-query.php's ttn_lastheard_events() is actually CALLED
// below (not before lastheard-query.php is required -- PHP only needs
// these defined by call time), so function_exists() checks inside
// ttn_lastheard_enrich_events() see them.
foreach (['enrich-allstarlink.php', 'enrich-radioid.php', 'enrich-qrz.php'] as $ttn_enrich_file) {
    $ttn_enrich_path = __DIR__ . '/includes/' . $ttn_enrich_file;
    if (file_exists($ttn_enrich_path)) {
        require_once $ttn_enrich_path;
    }
}
unset($ttn_enrich_file, $ttn_enrich_path);

require_once __DIR__ . '/includes/lastheard-query.php';
require_once __DIR__ . '/includes/lh-access.php';   // v14: public vs login split
// fix #11 (2026-12-15): the response differs by login, so no browser or
// proxy may cache it or hand one viewer's copy to another.
header('Cache-Control: private, no-store, max-age=0');
header('Vary: Cookie');

$events = ttn_lh_public_events(ttn_lh_feed_events(3));
$lh_access = ttn_lh_allowed_features();
$keyed  = ttn_lastheard_currently_keyed();

$page_title = 'Last Heard';
require_once TTN_INCLUDES . '/header.php'; // confirmed via grep on the live index.php (line 91)
?>
<style>
.lh-wrap{padding:3rem 5vw;background:var(--bg);color:var(--t1, #ddd)}
.lh-keyed{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:1rem;margin:1.5rem 0}
.lh-keyed .box{background:var(--panel);border:1px solid var(--border2);padding:0.9rem;font-size:0.85rem}
.lh-keyed .box.on{border-color:var(--green)}
.lh-keyed .box.stale{border-color:var(--amber)}
.lh-keyed h4{margin:0 0 0.4rem;font-size:0.75rem;letter-spacing:0.1em;text-transform:uppercase;color:var(--t3)}
.lh-keyed .idle{color:var(--t3)}
.lh-feed{background:var(--panel);border:1px solid var(--border2);margin-top:1rem;overflow-x:auto}
.lh-table{width:100%;border-collapse:collapse;font-size:0.85rem}
.lh-table thead th{text-align:left;font-size:0.7rem;letter-spacing:0.08em;text-transform:uppercase;color:var(--t3);padding:0.6rem 1rem;border-bottom:1px solid var(--border2);white-space:nowrap}
.lh-table tbody td{padding:0.5rem 1rem;border-bottom:1px solid var(--border2);vertical-align:top}
.lh-table tbody tr:last-child td{border-bottom:none}
.lh-table tbody tr:hover td{background:rgba(255,255,255,0.03)}
.lh-table .mode{color:var(--t3);font-size:0.7rem;text-transform:uppercase;white-space:nowrap}
.lh-table .idcol{white-space:nowrap;font-variant-numeric:tabular-nums}
.lh-table .via{white-space:nowrap;color:var(--t3);font-size:0.8rem}
.lh-table .call{color:var(--green);font-weight:700;white-space:nowrap}
.lh-table .ts{color:var(--t3);font-size:0.75rem;white-space:nowrap;font-variant-numeric:tabular-nums}
.lh-table .desc{color:var(--t1, #ddd)}
.lh-table .desc .sub{color:var(--t3);font-size:0.75rem}
.lh-empty{color:var(--t3);font-size:0.85rem;padding:1rem}
.lh-tools{display:flex;gap:1rem;align-items:center;margin-top:1rem;font-size:0.85rem;color:var(--t3);flex-wrap:wrap}
.lh-tools select,.lh-tools button,.lh-tools input{background:var(--panel);color:inherit;border:1px solid var(--border2);padding:0.3rem 0.6rem}
.lh-chips{display:flex;gap:0.35rem;flex-wrap:wrap}
.lh-chips .chip{border-radius:1rem;font-size:0.75rem;cursor:pointer}
.lh-chips .chip.on{border-color:var(--green);color:var(--green)}
.lh-more{text-align:center;padding:0.8rem}
.lh-grp{display:inline-block;font-size:0.7rem;padding:0 0.4rem;border:1px solid var(--border2);color:var(--t3);margin-left:0.4rem}
.lh-grp.ext{border-color:var(--amber);color:var(--amber)}
.lh-tip{position:relative;color:var(--t3);border-bottom:1px dotted currentColor;cursor:help;outline:none}
.lh-tip:hover::after,.lh-tip:focus::after{content:attr(data-tip);position:absolute;left:0;top:120%;z-index:5;background:var(--panel);border:1px solid var(--border2);padding:0.35rem 0.55rem;white-space:nowrap;font-size:0.75rem;color:var(--t1, #ddd);font-weight:400}
.lh-rollup{margin-top:2rem}
.lh-table tbody tr.lh-click{cursor:pointer}
.lh-table tr.lh-detail td{background:rgba(255,255,255,0.03);font-size:0.8rem}
.lh-dd{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:0.8rem 1.5rem;padding:0.4rem 0}
.lh-dd h5{margin:0 0 0.3rem;font-size:0.7rem;letter-spacing:0.08em;text-transform:uppercase;color:var(--t3)}
.lh-dd .kv{color:var(--t3)} .lh-dd .kv b{color:var(--t1, #ddd);font-weight:400}
.lh-dd textarea,.lh-dd input{width:100%;box-sizing:border-box;background:var(--panel);color:inherit;border:1px solid var(--border2);padding:0.3rem}
.lh-dd button{background:var(--panel);color:inherit;border:1px solid var(--border2);padding:0.25rem 0.6rem;cursor:pointer;margin-top:0.3rem}
.lh-ann{border-left:2px solid var(--border2);padding:0.2rem 0.5rem;margin:0.3rem 0}
.lh-ann.off{opacity:0.5;text-decoration:line-through}
.lh-feed a.call-link,.lh-keyed a.call-link{color:inherit;text-decoration:none;border-bottom:1px dotted currentColor}
.lh-feed a.call-link:hover,.lh-keyed a.call-link:hover{text-decoration:none;border-bottom-style:solid}
</style>
<div class="lh-wrap">
  <h1>Last Heard</h1>
  <p style="color:var(--t3)">Last 3 days public; older history for signed-in operators. <span id="lh-updated"></span></p>

  <div class="lh-keyed" id="lh-keyed"></div>

  <div class="lh-tools">
    <div class="lh-chips" data-group="mode">
      <button class="chip on" data-f="all">All modes</button>
      <button class="chip" data-f="AllStar">AllStar</button>
      <button class="chip" data-f="DMR">DMR</button>
      <button class="chip" data-f="P25">P25</button>
    </div>
    <div class="lh-chips" data-group="cat">
      <button class="chip on" data-f="all">Everyone</button>
      <button class="chip" data-f="ttn">TTN</button>
      <button class="chip" data-f="guest">Guests</button>
      <button class="chip" data-f="linked">Linked</button>
    </div>
    <select id="lh-node"><option value="">Any node</option></select>
    <select id="lh-tg"><option value="">Any talkgroup</option></select>
    <input id="lh-search" type="search" placeholder="Callsign" autocomplete="off">
    <select id="lh-days" style="display:none">
      <option value="3">3 days</option>
      <option value="7">7 days</option>
      <option value="30">30 days</option>
      <option value="90">90 days</option>
    </select>
    <span id="lh-count"></span>
  </div>

  <div class="lh-feed" id="lh-feed">
    <div class="lh-empty">Loading…</div>
  </div>
  <div class="lh-more" id="lh-more"></div>

  <div class="lh-rollup" id="lh-rollup"></div>
</div>
<script>
// fix #2 (2026-12-14): every value that goes into HTML is escaped (lhEsc/escAttr),
// and the seed JSON is hex-escaped so it cannot end the script block.
const seedEvents = <?= json_encode($events, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const seedKeyed  = <?= json_encode($keyed, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const lhAccess   = <?= json_encode($lh_access, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;   // v14: feature keys this visitor may use
let lhDays = 3;

function qrzLink(call) {
    // Raw callsign -> a link to its QRZ.com listing. Returns the plain
    // em-dash placeholder unchanged when there's no callsign to link.
    if (!call) return '—';
    const safe = String(call);
    return `<a class="call-link" href="https://www.qrz.com/db/${encodeURIComponent(safe)}" target="_blank" rel="noopener">${lhEsc(safe)}</a>`;
}

function idLink(e) {
    // The clickable technical identifier for this row -- ECR Hub
    // Monitor's Node#/Via pattern, adapted per-mode since TTN carries
    // three modes against ECR's two:
    //  - AllStar: the connecting node number -> its AllStarLink stats
    //    node-info page. URL pattern confirmed real (stats.allstarlink.org
    //    nodeinfo.cgi?node=<n>), not guessed.
    //  - DMR: src_id is NOT per-talker -- confirmed 2026-09-20 fixed at
    //    3147984 for every DMR event, the DVSwitch gateway's own constant
    //    registration ID, not the individual radio's. Previously linked
    //    to the DMR bridge leg's own AllStarLink node-info page (node
    //    1800) -- technically accurate (that IS the physical path the
    //    event came in on) but not what Bobby actually wants here: TGIF
    //    is TTN's confirmed real DMR network (not BrandMeister), so this
    //    now links to TGIF's own last-heard page instead, matching DMR
    //    entries to the network's own authoritative record rather than
    //    TTN's internal bridge-leg plumbing. tgif.network/lastheard.php
    //    confirmed live (2026-09-26 WebFetch) but with no visible
    //    per-talkgroup query parameter (?tg=, ?talkgroup=, or similar) --
    //    links to the page itself rather than guessing a deep-link URL
    //    shape on a public, grant-facing page. Worth revisiting if TGIF's
    //    own filter/URL scheme gets confirmed later.
    //  - P25: TTN's P25 designator is a fixed constant (276) for every
    //    single row -- there's no per-row destination the way DMR's
    //    src_id gives one. Links to pistar.uk's P25 reflector list (a
    //    real, previously-confirmed-reachable reference page) rather
    //    than a guessed dvref.com per-reflector URL -- that site's exact
    //    public page structure (vs. its documented API paths) isn't
    //    confirmed, and a guessed link risks a dead link on a public,
    //    grant-facing page. Worth revisiting if/when DVRef's real page
    //    structure gets confirmed.
    if (e.mode === 'AllStar' && e.detail) {
        return `<a class="call-link" href="http://stats.allstarlink.org/nodeinfo.cgi?node=${encodeURIComponent(e.detail)}" target="_blank" rel="noopener">${lhEsc(e.detail)}</a>`;
    }
    if (e.mode === 'DMR') {
        if (e.detail) {
            return `<a class="call-link" href="https://tgif.network/lastheard.php" target="_blank" rel="noopener">${lhEsc(e.detail)}</a>`;
        }
        return '—';
    }
    if (e.mode === 'P25' && e.detail) {
        return `<a class="call-link" href="https://www.pistar.uk/p25_reflectors.php" target="_blank" rel="noopener">${lhEsc(e.detail)}</a>`;
    }
    return e.detail ? lhEsc(e.detail) : '—';
}

function viaLabel(e) {
    // ECR's Node#/Via structure -- Via is the connecting path a row came
    // in on. AllStar: the connecting node itself (same identity as the ID
    // column -- TTN is single-hop, so these legitimately match, same as
    // most of ECR's own AllStar rows). DMR/P25: the fixed DVSwitch bridge
    // leg every event of that mode passes through (see idLink()'s comment
    // above for why there's no per-event distinction possible beyond mode
    // -- confirmed 2026-09-20, src_id is a constant gateway ID, not
    // per-talker).
    if (e.mode === 'AllStar') {
        if (e.via_label && !e.link_owner) return e.via_label;  // v13; v17: link rows use the tooltip
        return e.detail ? `Node ${e.detail}` : '—';
    }
    if (e.mode === 'DMR') return 'DMR bridge';
    if (e.mode === 'P25') return 'P25 bridge';
    return '—';
}

function renderKeyed(keyed) {
    // v9: AllStar switched from a single object-or-null (sys_telemetry's
    // one hub-wide "online?" reading) to a list, matching ptt_log's real
    // per-node granularity and DMR/P25's existing shape below -- see
    // ttn_lastheard_currently_keyed()'s own comment (lastheard-query.php)
    // for why. All three modes now render through the same loop instead
    // of AllStar being special-cased.
    const el = document.getElementById('lh-keyed');
    const boxes = [];
    for (const mode of ['AllStar', 'DMR', 'P25']) {
        const rows = keyed[mode] || [];
        if (!rows.length) { boxes.push(`<div class="box"><h4>${mode}</h4><span class="idle">Idle</span></div>`); continue; }
        boxes.push(rows.map(r => {
            // v10: DMR's talkgroup number now links out to TGIF's own
            // last-heard page (Bobby's ask, 2026-09-26) -- TGIF is TTN's
            // confirmed real DMR network, not BrandMeister. Matches the
            // same link added to idLink() below for the feed table's DMR
            // rows -- see that function's comment for why this links to
            // the bare page rather than a per-talkgroup URL.
            const tgLabel = mode === 'DMR' && r.talkgroup
                ? `<a class="call-link" href="https://tgif.network/lastheard.php" target="_blank" rel="noopener">${lhEsc(r.talkgroup)}</a>`
                : (r.talkgroup ? lhEsc(r.talkgroup) : '—');
            // v12: a link-type node (r.is_link_node -- EchoLink's own
            // "-L" registration suffix) never shows its registered
            // owner's callsign here -- that owner isn't necessarily who
            // it's actually carrying right now. See file header for the
            // confirmed incident (node 1900/"W4BWW-L").
            const label = mode === 'AllStar'
                ? (r.link_owner ? linkTalker(r.link_owner, r.asl_number, null) : r.is_link_node
                    ? (r.group_label ? `via link node ${lhEsc(r.asl_number)} — remote station unknown` : `via EchoLink link node ${lhEsc(r.asl_number)} — remote station unknown`)
                    : (r.callsign ? (r.talker_source ? `${qrzLink(r.callsign)} (${lhEsc(r.talker_source)} via ${lhEsc(r.asl_number)})` : linkTalker(r.callsign, r.asl_number, null)) : `Node ${lhEsc(r.asl_number)}`))

                : `${qrzLink(r.callsign)} → ${tgLabel}`;
            return `<div class="box on ${r.stale ? 'stale' : ''}"><h4>${mode}${r.stale ? ' (stale?)' : ''}</h4>${label}<br><span style="color:var(--t3);font-size:0.75rem">since ${lhEsc(r.since)}</span></div>`;
        }).join(''));
    }
    el.innerHTML = boxes.join('');
}

function enrichSummary(e) {
    // Namespaced by source deliberately (matches lastheard-query.php's
    // ttn_lastheard_enrich_events()) -- radioid.net and QRZ can both
    // return a name for the same callsign, so which source said it
    // stays visible rather than collapsing into one ambiguous field.
    const bits = [];
    const en = e.enrich || {};
    if (en.radioid && en.radioid.name) bits.push(en.radioid.name + (en.radioid.city ? ` (${en.radioid.city}, ${en.radioid.state || ''})`.replace(', )', ')') : ''));
    else if (en.qrz && en.qrz.name) bits.push(en.qrz.name + (en.qrz.location ? ` (${en.qrz.location})` : ''));
    if (en.allstarlink && en.allstarlink.freq) bits.push(en.allstarlink.freq + (en.allstarlink.ctcss ? ` / ${en.allstarlink.ctcss}` : ''));
    return lhEsc(bits.join(' · '));   // fix #2: plain text out
}

// v13 (2026-12-13): the old hard 50-row slice is gone. Rows page in
// 100 at a time ("Show more"), and a filter splits TTN traffic from
// linked non-TTN groups using the hub logger's group tag (rows from the
// ptt_log fallback carry no tag and count as "all" only).
let lhShown = 100;
let lhLast = [];
// v15: filters combine (AND): mode chip, category chip, node, talkgroup,
// callsign search. All modes shown by default -- P25 included (no
// default-off "chatter" class). Categories:
//   TTN    -- a TTN node keyed with no other talker known
//   Guests -- someone reaching TTN directly who isn't a TTN node or a
//             linked network: EchoLink callers, IAX/DVSwitch clients,
//             DMR/P25 digital-side talkers
//   Linked -- traffic through a linked non-TTN node (e.g. 40245)
// Bridge relays with no visible origin match only "Everyone".
const lhF = { mode: 'all', cat: 'all' };
function lhCategory(e) {
    if (e.mode === 'AllStar') {
        if (e.link_owner || (e.group && e.group !== 'ttn')) return 'linked';
        if (e.talker_source) return 'guest';          // echolink / iax / DMR / P25 carried in
        return e.group === 'ttn' || !e.group ? 'ttn' : 'linked';
    }
    if (e.relay_unmatched) return null;
    return 'guest';                                     // DMR/P25 digital-side talker
}
function lhNode(e) { return e.mode === 'AllStar' ? String(e.detail || '') : ''; }
function lhTg(e)   { return e.mode !== 'AllStar' && e.detail ? `${e.mode} ${e.detail}` : ''; }
function lhFilter(events) {
    const q = (document.getElementById('lh-search').value || '').trim().toUpperCase();
    const node = document.getElementById('lh-node').value;
    const tg = document.getElementById('lh-tg').value;
    return events.filter(e => {
        if (lhF.mode !== 'all' && e.mode !== lhF.mode) return false;
        if (lhF.cat !== 'all' && lhCategory(e) !== lhF.cat) return false;
        if (node && lhNode(e) !== node) return false;
        if (tg && lhTg(e) !== tg) return false;
        if (!q) return true;
        return [e.callsign, e.link_owner].some(v => v && String(v).toUpperCase().includes(q));
    });
}
// Node / talkgroup choices come from the rows in the current window.
function lhFillSelect(id, values, anyLabel) {
    const el = document.getElementById(id), cur = el.value;
    const opts = [...new Set(values.filter(Boolean))].sort((a, b) => a.localeCompare(b, undefined, { numeric: true }));
    el.innerHTML = `<option value="">${anyLabel}</option>` + opts.map(v => `<option${v === cur ? ' selected' : ''}>${escAttr(v)}</option>`).join('');
}
// v17: linked non-TTN node as talker line -- "WA4ADT 40245 (link)". The
// "(link)" carries a hover/tap tooltip (via label, nodes behind, group);
// nothing extra on the row itself.
function escAttr(t) { return lhEsc(t); }   // fix #2: one escaper for text and attributes
function linkTalker(owner, node, e) {
    const tip = [];
    if (e && e.via_label) tip.push(e.via_label);
    // every hub-logged node row says how many nodes sit behind it, 0 included
    // (field is absent for public viewers and for pre-hub ptt_log rows)
    if (e && e.behind_count !== undefined && e.behind_count !== null)
        tip.push(e.behind_count ? `${e.behind_count} nodes behind link` : 'no nodes behind link');
    if (e && e.group_label && ['direct', 'behind_single', 'probable'].includes(e.group_confidence)) tip.push(e.group_label);
    const t = tip.length ? ` data-tip="${escAttr(tip.join(' · '))}" tabindex="0"` : '';
    return `${owner ? qrzLink(owner) + ' ' : ''}${lhEsc(node)} <span class="lh-tip"${t}>(link)</span>`;
}
// v16: row drill-down (row_drilldown tier). Click a row -> detail panel
// under it: times, IDs, via / nodes behind the link, TTN nodes linked at
// the time, notes and corrections. The panel survives the 5 s refresh,
// and the refresh pauses while you're typing in it.
let lhRowsShown = [];
let lhOpen = null;          // {key, html}
let lhCsrf = null;
function lhEsc(t) {   // fix #2: safe in text and in quoted attributes
    return t == null ? '' : String(t).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}
function lhWireDrill() {
    document.querySelectorAll('#lh-feed tr.lh-click').forEach(tr => tr.addEventListener('click', () => lhToggle(tr)));
    if (lhOpen) {
        const tr = [...document.querySelectorAll('#lh-feed tr.lh-click')].find(t => t.dataset.key === lhOpen.key);
        if (tr) tr.insertAdjacentHTML('afterend', lhOpen.html), lhWireForms(tr.dataset.key, tr.dataset.hub);
        else lhOpen = null;
    }
}
function lhPanelBusy() {
    const a = document.activeElement;
    return a && a.closest && a.closest('tr.lh-detail') && (a.tagName === 'TEXTAREA' || a.tagName === 'INPUT');
}
async function lhToggle(tr) {
    const next = tr.nextElementSibling;
    if (next && next.classList.contains('lh-detail')) { next.remove(); lhOpen = null; return; }
    document.querySelectorAll('#lh-feed tr.lh-detail').forEach(x => x.remove());
    await lhLoadPanel(tr.dataset.key, tr.dataset.hub);
}
async function lhLoadPanel(key, hub) {
    const e = lhRowsShown.find(x => x.event_key === key) || {};
    let d = {};
    try {
        const r = await fetch(`/api/lastheard-row.php?key=${encodeURIComponent(key)}&hub_id=${encodeURIComponent(hub || '')}`);
        d = await r.json();
    } catch (err) { d = { error: 'could not load detail' }; }
    lhCsrf = d.csrf || lhCsrf;
    const kv = (k, v) => v == null || v === '' || (Array.isArray(v) && !v.length) ? '' : `<div class="kv">${lhEsc(k)}: <b>${lhEsc(Array.isArray(v) ? v.join(', ') : v)}</b></div>`;
    const h = d.hub || {};
    const behind = (h.behind || []).map(n => n + (h.behind_info && h.behind_info[n] ? ` ${h.behind_info[n].call}` : ''));
    // every node in the hub tree except the one that keyed and the nodes
    // behind it = where this transmission went out to
    const own = new Set([String(e.detail), ...(h.behind || []).map(String)]);
    const heard = (h.tree || []).filter(n => !own.has(String(n)))
        .map(n => n + (h.tree_info && h.tree_info[n] ? ` ${h.tree_info[n]}` : '')
                    + (h.tree_label && h.tree_label[n] ? ` (${h.tree_label[n]})` : ''));
    const anns = (d.annotations || []).map(a => `<div class="lh-ann${a.kind === 'correction' && a.active != 1 ? ' off' : ''}">
        ${a.kind === 'correction' ? `<b>Correction</b> callsign → ${lhEsc(a.value)}${a.body ? ' — ' + lhEsc(a.body) : ''}` : lhEsc(a.body)}
        <div class="kv">${lhEsc(a.author_call)} · ${lhEsc(a.created_at)}${a.kind === 'correction' && a.active == 1 && d.can && d.can.corrections ? ` · <button data-withdraw="${Number(a.id)}">withdraw</button>` : ''}</div></div>`).join('');
    const html = `<tr class="lh-detail"><td colspan="6"><div class="lh-dd">
        <div><h5>Transmission</h5>${kv('Mode', e.mode)}${kv(e.mode === 'AllStar' ? 'Node' : 'Talkgroup', e.detail)}${kv('Start (UTC)', e.connected_at)}${kv('End (UTC)', e.disconnected_at || h.end)}${kv('Duration', e.duration_s != null ? fmtDur(e.duration_s) : null)}${kv('End reason', h.end_reason)}${kv('Source radio ID', e.src_id)}${kv('Talker', h.talker_call || h.talker)}${kv('Talker source', e.talker_source || h.talker_source)}${kv('Relayed to', e.relayed_to)}${kv('Carried to', e.carried_to)}</div>
        <div><h5>Node path</h5>${kv('Via', e.via_label || h.via_label)}${kv('Group', (e.group_label || h.group_label) ? `${e.group_label || h.group_label} (${e.group_confidence || h.group_confidence || '?'})` : null)}${d.hub ? kv(`Nodes behind ${e.detail || 'link'}`, behind.length ? `${behind.length}: ${behind.join(', ')}` : 'none') : ''}${heard.length ? kv(`Heard by (${heard.length})`, heard) : ''}${kv('TTN nodes linked then', h.ttn_linked)}${kv('Nodes in hub tree', h.tree ? h.tree.length : null)}${d.error ? `<div class="kv">${lhEsc(d.error)}</div>` : ''}</div>
        <div><h5>Notes & corrections</h5>${anns || '<div class="kv">None yet.</div>'}${d.annotations_error ? `<div class="kv">${lhEsc(d.annotations_error)}</div>` : ''}
          ${d.can && d.can.notes ? `<textarea rows="2" class="lh-note" placeholder="Add a note"></textarea><button class="lh-note-save">Save note</button>` : ''}
          ${d.can && d.can.corrections ? `<input class="lh-corr" placeholder="Correct callsign to…"><input class="lh-corr-why" placeholder="Why (optional)"><button class="lh-corr-save">Save correction</button>` : ''}
          <div class="kv lh-msg"></div></div>
    </div></td></tr>`;
    const tr = [...document.querySelectorAll('#lh-feed tr.lh-click')].find(t => t.dataset.key === key);
    document.querySelectorAll('#lh-feed tr.lh-detail').forEach(x => x.remove());
    if (!tr) return;
    tr.insertAdjacentHTML('afterend', html);
    lhOpen = { key, html };
    lhWireForms(key, hub);
}
function lhWireForms(key, hub) {
    const panel = [...document.querySelectorAll('#lh-feed tr.lh-detail')][0];
    if (!panel) return;
    const post = async (fields) => {
        const fd = new FormData();
        Object.entries(Object.assign({ key, csrf_token: lhCsrf }, fields)).forEach(([k, v]) => fd.append(k, v));
        const r = await fetch('/api/lastheard-row.php', { method: 'POST', body: fd });
        const j = await r.json().catch(() => ({ error: 'save failed' }));
        lhCsrf = j.csrf || lhCsrf;
        if (j.ok) { await lhLoadPanel(key, hub); refresh(); }
        else panel.querySelector('.lh-msg').textContent = j.error || 'save failed';
    };
    const ns = panel.querySelector('.lh-note-save');
    if (ns) ns.addEventListener('click', ev => { ev.stopPropagation(); post({ action: 'note', body: panel.querySelector('.lh-note').value }); });
    const cs = panel.querySelector('.lh-corr-save');
    if (cs) cs.addEventListener('click', ev => { ev.stopPropagation(); post({ action: 'correction', value: panel.querySelector('.lh-corr').value, body: panel.querySelector('.lh-corr-why').value }); });
    panel.querySelectorAll('[data-withdraw]').forEach(b => b.addEventListener('click', ev => { ev.stopPropagation(); post({ action: 'withdraw', id: b.dataset.withdraw }); }));
    panel.addEventListener('click', ev => ev.stopPropagation());
}

// v17: every AllStar node row reads "CALL NODE (link)" -- 40245 and TTN
// nodes alike (e.g. "K4CP 625410 (link)"); the "(link)" tooltip carries the
// node path for signed-in viewers. A talker named past the node (EchoLink
// caller on 1900) keeps its source badge. IAX clients (no node number) and
// DMR/P25 rows show just the callsign.
function lhCallCell(e) {
    if (e.mode === 'AllStar' && /^\d+$/.test(String(e.detail || ''))) {
        const call = e.link_owner || e.callsign;
        // v18: a remote collector named the node that really keyed behind
        // the link -> "N2KEJ 27233 (link) via 40245"
        if (e.talker_source === 'collector' && e.talker_node && String(e.talker_node) !== String(e.detail)) {
            return linkTalker(call, e.talker_node, e) + ` <span class="kv">via ${lhEsc(e.detail)}</span>`;
        }
        const badge = e.talker_source && !String(e.talker_source).startsWith('collector')
            ? ` <span class="lh-grp">${lhEsc(e.talker_source)}</span>` : '';
        return linkTalker(call, e.detail, e) + badge;
    }
    return e.callsign ? qrzLink(e.callsign) + (e.talker_source ? ` <span class="lh-grp">${lhEsc(e.talker_source)}</span>` : '') : '—';
}

function fmtDur(s) {
    if (s === null || s === undefined) return '';
    s = Math.round(s);
    return s >= 60 ? `${Math.floor(s / 60)}m ${s % 60}s` : `${s}s`;
}
function renderFeed(allEvents) {
    lhLast = allEvents;
    lhFillSelect('lh-node', allEvents.map(lhNode), 'Any node');
    lhFillSelect('lh-tg', allEvents.map(lhTg), 'Any talkgroup');
    const el = document.getElementById('lh-feed');
    const events = lhFilter(allEvents);
    document.getElementById('lh-count').textContent = `${events.length} transmissions`;
    const more = document.getElementById('lh-more');
    more.innerHTML = events.length > lhShown
        ? `<button onclick="lhShown += 100; renderFeed(lhLast)">Show more (${events.length - lhShown} left)</button>` : '';
    if (!events.length) { el.innerHTML = '<div class="lh-empty">No activity in this window.</div>'; return; }
    // Already newest-first -- ttn_lastheard_events() returns connected_at
    // DESC server-side, so no client-side sort needed here.
    const rows = events.slice(0, lhShown).map(e => {
        const extra = enrichSummary(e);
        const locHtml = e.location ? `<div class="sub">${lhEsc(e.location)}</div>` : '';
        const extraHtml = extra ? `<div class="sub">${extra}</div>` : '';
        // v11: DMR/P25 rows relayed from a real AllStar keyup (confirmed
        // live this session as a genuine event-triggered relay through
        // the DVSwitch bridge, not an independent heartbeat -- see
        // ttn_lastheard_events()'s comment) show which node triggered
        // them, per Bobby's root-node principle: this is the SAME event
        // crossing the bridge, not an unrelated origination, and the row
        // needs to say so rather than sitting there bare and unlinked.
        // v12: a relay actually triggered by a link-type node (e.g.
        // node 1900, Bobby's own EchoLink proxy) is tagged
        // `relayed_via_link_node` instead of `relayed_from` -- shown
        // with neither a callsign nor a link-out, since the registered
        // owner isn't who's actually occupying it (the confirmed
        // incident this round -- see file header).
        // v13: hub logger's group tag. Non-TTN groups are marked so linked
        // traffic (e.g. N2KEJ 6m / AL group through 40245) is visibly not
        // counted as TTN use. 'ambiguous' = more than one group sat behind
        // the link; the hub can't see past the adjacent node to say which.
        // v17: linked non-TTN rows carry their group / behind-count in the
        // "(link)" tooltip instead of on the row.
        const grpHtml = (e.group && !e.link_owner)
            ? `<div class="sub"><span class="lh-grp ${e.group !== 'ttn' ? 'ext' : ''}">${lhEsc(e.group_label)}</span></div>`
            : '';
        // v15: one transmission = one entry. relayed_to = the bridge passed
        // this AllStar keyup on; carried_to = a digital-side talker reached
        // AllStar (and the other digital mode); relay_unmatched = a bridge
        // relay whose AllStar origin isn't on this page.
        const originHtml = (e.relayed_to && e.relayed_to.length ? `<span class="lh-grp">Relayed to ${lhEsc(e.relayed_to.join(', '))}</span>` : '')
            + (e.carried_to && e.carried_to.length ? `<span class="lh-grp">Carried to ${lhEsc(e.carried_to.join(', '))}</span>` : '')
            + (e.relay_unmatched ? '<div class="sub">Bridge relay — origin not shown</div>' : '');
        const relayHtml = e.relayed_from
            ? `<div class="sub">Relayed from <a class="call-link" href="http://stats.allstarlink.org/nodeinfo.cgi?node=${encodeURIComponent(e.relayed_from)}" target="_blank" rel="noopener">AllStar node ${lhEsc(e.relayed_from)}</a></div>`
            : (e.relayed_via_link_node
                ? `<div class="sub">Relayed via EchoLink link node ${lhEsc(e.relayed_via_link_node)} — remote station unknown</div>`
                : '');
        const canDrill = lhAccess.includes('row_drilldown');
        const badges = (e.corrected ? ' <span class="lh-grp">corrected</span>' : '')
            + (e.note_count ? ` <span class="lh-grp">${Number(e.note_count)} note${e.note_count > 1 ? 's' : ''}</span>` : '');
        return `
        <tr${canDrill ? ` class="lh-click" data-key="${escAttr(e.event_key || '')}" data-hub="${escAttr(e.hub_id || '')}"` : ''}>
            <td class="mode">${lhEsc(e.mode)}${badges}</td>
            <td class="idcol">${idLink(e)}</td>
            <td class="via">${lhEsc(viaLabel(e))}</td>
            <td class="call">${lhCallCell(e)}</td>
            <td class="ts">${lhEsc(e.connected_at)}${e.duration_s != null ? ` <span style="color:var(--t3)">· ${fmtDur(e.duration_s)}</span>` : ''}</td>
            <td class="desc">${grpHtml}${locHtml}${extraHtml}${originHtml}${relayHtml}</td>
        </tr>`;
    }).join('');
    lhRowsShown = events.slice(0, lhShown);
    el.innerHTML = `<table class="lh-table">
        <thead><tr><th>Type</th><th>ID</th><th>Via</th><th>Callsign</th><th>Time (UTC)</th><th>Details</th></tr></thead>
        <tbody>${rows}</tbody>
    </table>`;
    lhWireDrill();
}

renderKeyed(seedKeyed);
renderFeed(seedEvents);
document.querySelectorAll('.lh-chips').forEach(g => g.querySelectorAll('.chip').forEach(b => b.addEventListener('click', () => {
    g.querySelectorAll('.chip').forEach(x => x.classList.remove('on'));
    b.classList.add('on'); lhF[g.dataset.group] = b.dataset.f; lhShown = 100; renderFeed(lhLast);
})));
['lh-search', 'lh-node', 'lh-tg'].forEach(id => document.getElementById(id)
    .addEventListener(id === 'lh-search' ? 'input' : 'change', () => { lhShown = 100; renderFeed(lhLast); }));
// v14: older history only for the 'history' tier (the API enforces it too)
if (lhAccess.includes('history')) {
    const d = document.getElementById('lh-days');
    d.style.display = '';
    d.addEventListener('change', () => { lhDays = parseInt(d.value, 10) || 3; lhShown = 100; refresh(); });
}

// v13: rollup panel -- the feed only returns `rollup` to a logged-in
// session, so anonymous visitors simply never see this section.
async function loadRollup() {
    try {
        const res = await fetch('/api/lastheard-feed.php?days=1&rollup=day');
        if (!res.ok) return;
        const data = await res.json();
        if (!data.rollup || !data.rollup.length) return;
        const rows = data.rollup.map(r => `<tr><td class="ts">${lhEsc(r.period)}</td><td>${lhEsc(r.group_label)}</td><td>${lhEsc(r.sessions)}</td><td>${lhEsc(r.talk_minutes)}</td><td class="via">${lhEsc((r.via_nodes || []).join(', '))}</td></tr>`).join('');
        document.getElementById('lh-rollup').innerHTML = `<h3>Daily rollup by group (operators only)</h3>
          <div class="lh-feed"><table class="lh-table"><thead><tr><th>Day</th><th>Group</th><th>Keyups</th><th>Talk min</th><th>Via</th></tr></thead><tbody>${rows}</tbody></table></div>`;
    } catch (e) { console.error('[lastheard] rollup load failed:', e); }
}
loadRollup();
document.getElementById('lh-updated').textContent = 'Updated ' + new Date().toLocaleTimeString();

async function refresh() {
    if (lhPanelBusy()) return;   // v16: don't wipe a note being typed
    try {
        // ASSUMPTION: fetch path -- adjust if api/ isn't served at /api/ off this page's own path.
        const res = await fetch('/api/lastheard-feed.php?days=' + lhDays);
        if (!res.ok) return;
        const data = await res.json();
        renderKeyed(data.currently_keyed);
        renderFeed(data.events);
        document.getElementById('lh-updated').textContent = 'Updated ' + new Date().toLocaleTimeString();
    } catch (e) {
        // v9: was a silent catch -- a real failure here (bad fetch path,
        // a render-shape mismatch, anything) left the page frozen on its
        // last good render with zero visible signal, indistinguishable
        // from "nothing new happened." Logging it doesn't fix a failure,
        // but a page that's been silently stuck for hours is a real
        // symptom worth being able to catch from the browser console
        // instead of guessing blind.
        console.error('[lastheard] refresh failed, keeping last good render:', e);
    }
}
// 5s, down from 30s -- paired with the proposed systemd log-tailer
// daemon (replaces the 5-min cron) so the page's own staleness stops
// being the bottleneck once the backend actually updates near-instantly.
setInterval(refresh, 5000);
</script>
<?php require_once TTN_INCLUDES . '/footer.php'; // confirmed via grep on the live index.php (line 462) ?>
