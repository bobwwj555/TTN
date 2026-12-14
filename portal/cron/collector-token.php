<?php
/**
 * Make (or replace) the push token for a remote collector. CLI only.
 *   php /var/www/html/cron/collector-token.php 40245 "WA4ADT Danny"
 * Prints the token ONCE; only its SHA-256 is stored. Any older token for
 * the same node is deactivated.
 *   php /var/www/html/cron/collector-token.php 40245 --revoke
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once '/etc/ttn_config.php';
require_once TTN_INCLUDES . '/db.php';
$node = $argv[1] ?? '';
if (!ctype_digit($node)) { fwrite(STDERR, "usage: collector-token.php <node> \"<label>\" | --revoke\n"); exit(1); }
db_execute("UPDATE lh_collector SET active = 0 WHERE host_node = ?", [$node]);
if (($argv[2] ?? '') === '--revoke') { echo "revoked all tokens for $node\n"; exit(0); }
$tok = bin2hex(random_bytes(24));
db_insert('lh_collector', ['host_node' => $node, 'label' => $argv[2] ?? null, 'token_sha256' => hash('sha256', $tok)]);
echo "token for node $node (shown once -- put it in the collector's /etc/ttn-collector.ini):\n$tok\n";
