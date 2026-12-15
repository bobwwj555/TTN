<?php
/**
 * TTN collector one-line installer. LOCATION: portal/api/collector-install.php
 * 2026-12-14. Three calls, all from the node:
 *   GET  ?c=<code>          the install script (the code is checked, not used up)
 *   GET  ?f=collector       the collector program itself (public, no secrets)
 *   POST code=<code>        trades the setup code for the node's own token (single use)
 */
require_once '/etc/ttn_config.php';
require_once TTN_INCLUDES . '/db.php';
require_once TTN_INCLUDES . '/collector-access.php';   // fix #3: re-check the code's maker at trade time

$site = rtrim(s('site_url', 'https://ttn.radio'), '/');
function ci_fail(int $c, string $m) { header('Content-Type: text/plain');   // 200 on purpose: curl -f would hide the message
    echo "echo 'TTN collector: $m'; exit 1\n"; exit; }
function ci_code_row(string $code) {
    if (!preg_match('/^[0-9a-f]{24}$/', $code)) return null;
    return db_row("SELECT * FROM lh_collector_enroll WHERE code_sha256 = ? AND used_at IS NULL AND expires_at > NOW()",
                  [hash('sha256', $code)]);
}

if (($_GET['f'] ?? '') === 'collector') {
    header('Content-Type: text/plain');
    readfile(TTN_INCLUDES . '/collector/ttn-collector.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: text/plain');
    $row = ci_code_row((string)($_POST['code'] ?? ''));
    if (!$row) { http_response_code(403); echo "ERR setup code used or expired"; exit; }
    if (!ttn_collector_op_may((int)$row['operator_id'], (string)$row['host_node'])) {
        http_response_code(403); echo "ERR the login that made this code may no longer set up node {$row['host_node']}"; exit;
    }
    $tok = bin2hex(random_bytes(24));
    // fix #8 (2026-12-15): the code is spent only if THIS request flipped
    // used_at. Two nodes racing the same code: the loser gets 403, no token.
    $won = db_transaction(function () use ($row, $tok) {
        $n = db_execute("UPDATE lh_collector_enroll SET used_at = NOW(), used_ip = ? WHERE id = ? AND used_at IS NULL AND expires_at > NOW()",
                        [$_SERVER['REMOTE_ADDR'] ?? '', $row['id']]);
        if ($n !== 1) {
            return false;   // nothing else written; the transaction commits empty
        }
        db_execute("UPDATE lh_collector SET active = 0, revoked_at = NOW() WHERE host_node = ? AND active = 1", [$row['host_node']]);
        $op = db_row("SELECT callsign FROM operators WHERE id = ?", [$row['operator_id']]);
        db_insert('lh_collector', ['host_node' => $row['host_node'], 'label' => ($op['callsign'] ?? '') . ' self-install',
            'operator_id' => $row['operator_id'], 'token_sha256' => hash('sha256', $tok)]);
        return true;
    });
    if (!$won) { http_response_code(403); echo "ERR setup code used or expired"; exit; }
    echo "OK $tok";
    exit;
}

$code = (string)($_GET['c'] ?? '');
$row = ci_code_row($code);
if (!$row) ci_fail(403, 'this install command was already used or is more than 30 minutes old. Get a new one from the My Collectors page.');
$node = $row['host_node'];
header('Content-Type: text/plain');
echo <<<SH
#!/bin/sh
# TTN Last Heard collector install for node $node (from $site, My Collectors page).
# Read-only on this node: adds only /usr/local/bin/ttn-collector, /etc/ttn-collector.ini,
# /var/lib/ttn-collector/ and ttn-collector.service. Changes no AllStar/Asterisk config.
set -e
[ "\$(id -u)" = 0 ] || { echo "TTN collector: run as root"; exit 1; }
command -v php >/dev/null || { echo "TTN collector: php not found on this node"; exit 1; }
command -v systemctl >/dev/null || { echo "TTN collector: systemd not found on this node"; exit 1; }
echo "TTN collector: fetching program"
curl -fsSL '$site/api/collector-install.php?f=collector' -o /tmp/ttn-collector.\$\$
php -l /tmp/ttn-collector.\$\$ >/dev/null || { echo "TTN collector: download damaged, try again"; exit 1; }
echo "TTN collector: registering node $node"
R=\$(curl -fsS -d 'code=$code' '$site/api/collector-install.php') || { echo "TTN collector: code refused (used or expired). Get a new command."; exit 1; }
TOKEN=\${R#OK }
[ "\$TOKEN" != "\$R" ] || { echo "TTN collector: \$R"; exit 1; }
install -m 755 /tmp/ttn-collector.\$\$ /usr/local/bin/ttn-collector; rm -f /tmp/ttn-collector.\$\$
OLD=\$(grep -A20 '^\[ami\]' /etc/ttn-collector.ini 2>/dev/null | grep -v '^;' || true)
umask 077
printf '[collector]\\nnode = %s\\ntoken = %s\\npush_url = %s\\npoll_s = 1\\n\\n' '$node' "\$TOKEN" '$site/api/collector-receive.php' > /etc/ttn-collector.ini
if [ -n "\$OLD" ]; then echo "\$OLD" >> /etc/ttn-collector.ini
else printf '; [ami] only if the login is not found on its own:\\n; host = 127.0.0.1\\n; port = 5038\\n; user =\\n; secret =\\n' >> /etc/ttn-collector.ini; fi
mkdir -p /var/lib/ttn-collector
cat > /etc/systemd/system/ttn-collector.service <<'UNIT'
[Unit]
Description=TTN read-only Last Heard collector
After=network-online.target asterisk.service
[Service]
ExecStart=/usr/bin/env php /usr/local/bin/ttn-collector
Restart=always
RestartSec=15
Nice=10
# fix #19 (2026-12-15): sandboxed. Still root, because the AMI login it reads
# (Allmon/Supermon ini) is root-only on many HamVoIP/ASL builds -- but it
# can't gain privileges and can write only its own queue folder.
NoNewPrivileges=yes
ProtectSystem=strict
ReadWritePaths=/var/lib/ttn-collector
ProtectHome=yes
PrivateTmp=yes
ProtectKernelTunables=yes
ProtectControlGroups=yes
RestrictSUIDSGID=yes
[Install]
WantedBy=multi-user.target
UNIT
echo "TTN collector: checking"
if ! php /usr/local/bin/ttn-collector --check; then
  echo "TTN collector: check FAILED, service not started. If it says no AMI login, put it under [ami] in /etc/ttn-collector.ini, then get a new install command."
  exit 1
fi
systemctl daemon-reload
systemctl enable ttn-collector >/dev/null 2>&1
systemctl restart ttn-collector
echo "TTN collector: installed and running on node $node."

SH;
