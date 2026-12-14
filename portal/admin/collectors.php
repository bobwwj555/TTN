<?php
/**
 * TTN -- My Collectors. LOCATION: portal/admin/collectors.php. 2026-12-14.
 *
 * Any TTN login can put a Last Heard collector on a node they're trustee
 * for (or on a site they've been given), with no help from an admin:
 *   1. Press "Get install command" on the node's row.
 *   2. Paste the one line it shows into the node's shell as root.
 * The line carries a 30-minute, single-use setup code; the node trades it
 * for its own token, so nobody sees or copies a token. Setting up again,
 * or "Remove", shuts the old token off at once.
 */
require_once '/etc/ttn_config.php';
require_once TTN_INCLUDES . '/db.php';
require_once TTN_INCLUDES . '/auth.php';
require_once TTN_INCLUDES . '/collector-access.php';
ttn_require_login();

$adm_title = 'My Collectors';
$adm_page  = 'collectors';
$op        = ttn_current_operator();
$site      = rtrim(s('site_url', 'https://ttn.radio'), '/');
$msg = $err = '';
$install_line = '';
$mine = ttn_collector_my_nodes();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $node = trim((string)($_POST['node'] ?? ''));
    if (!ttn_csrf_verify($_POST['csrf_token'] ?? '')) {
        $err = 'Form expired. Reload the page and try again.';
    } elseif (!ttn_collector_may($node)) {
        $err = "Your login can't set up node $node. A TTN admin can add you to that node's site.";
    } elseif (($_POST['action'] ?? '') === 'enroll') {
        $code = bin2hex(random_bytes(12));
        db_execute("UPDATE lh_collector_enroll SET expires_at = NOW() WHERE host_node = ? AND used_at IS NULL", [$node]);
        db_insert('lh_collector_enroll', ['code_sha256' => hash('sha256', $code), 'host_node' => $node,
            'operator_id' => $op['id'], 'expires_at' => date('Y-m-d H:i:s', time() + 1800)]);
        $install_line = "curl -fsSL '$site/api/collector-install.php?c=$code' | sh";
    } elseif (($_POST['action'] ?? '') === 'remove') {
        db_execute("UPDATE lh_collector SET active = 0, revoked_at = NOW() WHERE host_node = ? AND active = 1", [$node]);
        $msg = "Node $node's collector is shut off. Run the uninstall line on the node to remove its files.";
    }
}

$status = [];
foreach (db_rows("SELECT host_node, label, last_seen, version, active FROM lh_collector
                   WHERE id IN (SELECT MAX(id) FROM lh_collector GROUP BY host_node)") as $r) {
    $status[$r['host_node']] = $r;
}
$nodes = $mine;
if (ttn_has_role('admin')) {   // admins also see collectors on nodes not in sys_asl
    foreach ($status as $n => $r) if (!isset($nodes[$n])) $nodes[$n] = ['node' => $n, 'label' => $r['label'], 'callsign' => ''];
}
$uninstall = 'systemctl disable --now ttn-collector; rm -rf /usr/local/bin/ttn-collector /etc/ttn-collector.ini /var/lib/ttn-collector /etc/systemd/system/ttn-collector.service; systemctl daemon-reload';
function hc($s) { return htmlspecialchars((string)$s); }

require_once TTN_INCLUDES . '/admin_head.php';
require_once TTN_INCLUDES . '/admin_nav.php';
?>
<div class="adm-main">
<div class="adm-topbar"><div class="adm-topbar-title">My Collectors</div></div>
<div class="adm-body">
<?php if ($msg): ?><div class="msg-ok"><?= hc($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="msg-err"><?= hc($err) ?></div><?php endif; ?>

<?php if ($install_line): ?>
<div class="panel" style="margin-bottom:1.5rem">
  <div class="panel-hd">Install on node <?= hc($node) ?>: paste this into the node's shell as root</div>
  <div class="panel-body">
    <pre id="cl" style="white-space:pre-wrap;word-break:break-all;font-family:var(--mono)"><?= hc($install_line) ?></pre>
    <button type="button" onclick="navigator.clipboard.writeText(document.getElementById('cl').textContent)">Copy</button>
    <p style="color:var(--t3);font-size:0.8rem">Works once, within 30 minutes. The collector only reads the node's
      status and sends key times to TTN; it changes nothing in the node's AllStar setup. If the install says it
      failed, fix what it names and press the button again. Any older install for this node stops working.</p>
  </div>
</div>
<?php endif; ?>

<div class="panel">
  <div class="panel-hd">Nodes you can put a collector on</div>
  <div class="panel-body">
  <?php if (!$nodes): ?>
    <p>No nodes are tied to your login (<?= hc($op['callsign']) ?>). A node shows here when its system's trustee
       callsign is yours, or when a TTN admin gives you access to its site.</p>
  <?php else: ?>
  <table class="adm-table" style="width:100%">
    <tr><th>Node</th><th>Label</th><th>Collector</th><th>Last heard from</th><th>Version</th><th></th></tr>
    <?php foreach ($nodes as $n => $r): $st = $status[$n] ?? null; $on = $st && $st['active']; ?>
    <tr>
      <td><?= hc($n) ?></td>
      <td><?= hc($r['label'] ?? '') ?></td>
      <td><?= $on ? ($st['last_seen'] ? 'running' : 'waiting for node') : ($st ? 'removed' : 'none') ?></td>
      <td><?= $on && $st['last_seen'] ? hc($st['last_seen']) . ' (portal time)' : '' ?></td>
      <td style="font-size:0.8rem"><?= $on ? hc($st['version']) : '' ?></td>
      <td style="white-space:nowrap">
        <form method="post" style="display:inline"><?= ttn_csrf_field() ?>
          <input type="hidden" name="node" value="<?= hc($n) ?>"><input type="hidden" name="action" value="enroll">
          <button><?= $on ? 'Reinstall' : 'Get install command' ?></button></form>
        <?php if ($on): ?>
        <form method="post" style="display:inline" onsubmit="return confirm('Shut off the collector on node <?= hc($n) ?>?')"><?= ttn_csrf_field() ?>
          <input type="hidden" name="node" value="<?= hc($n) ?>"><input type="hidden" name="action" value="remove">
          <button>Remove</button></form>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
  <p style="color:var(--t3);font-size:0.8rem;margin-top:1rem">To take the files off a node, run this as root on the node:<br>
    <code style="word-break:break-all"><?= hc($uninstall) ?></code></p>
  </div>
</div>
</div></div></body></html>
