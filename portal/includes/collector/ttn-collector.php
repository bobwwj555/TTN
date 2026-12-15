#!/usr/bin/env php
<?php
/**
 * TTN node collector -- runs ON A REMOTE NODE (first host: 40245, WA4ADT).
 * Installed as /usr/local/bin/ttn-collector, systemd ttn-collector.service,
 * by the one-line command from the portal's My Collectors page (2026-12-14).
 *
 * READ-ONLY on the node: it logs into the node's AMI and only asks for
 * status (RptStatus XStat, "core show version"). It changes no config,
 * writes nothing but its own queue file, and pushes OUT over HTTPS to the
 * TTN portal with its own token. Uninstall: see ttn_collector_install.
 *
 * What it reports, per key on this node:
 *   source = "local"   -- the node's own receiver keyed (the owner / local RF)
 *   source = <node>    -- a directly linked node keyed into this node
 *                         (e.g. 27233 N2KEJ, or an AL group node)
 * with start and end times, plus this node's own clock (sent_ts) on every post
 * so the hub can correct for a node clock that is off. Talkers past those
 * linked nodes stay node-level.
 *
 * Works on HamVoIP, ASL2 and ASL3: AMI port and login come from the node's
 * own Allmon/Supermon ini (HamVoIP/ASL2 usually 5038, ASL3 5040), or from
 * [ami] in /etc/ttn-collector.ini.
 *
 *   ttn-collector --check    show detected version, AMI, links, push URL; sends one heartbeat
 *   ttn-collector            run (systemd)
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }   // never runs as a web page

const CONF = '/etc/ttn-collector.ini';
const QUEUE = '/var/lib/ttn-collector/queue.json';

$c = file_exists(CONF) ? parse_ini_file(CONF, true) : [];
$g = $c['collector'] ?? [];
$NODE  = trim((string)($g['node'] ?? ''));
$TOKEN = trim((string)($g['token'] ?? ''));
$URL   = trim((string)($g['push_url'] ?? ''));
$POLL  = (float)($g['poll_s'] ?? 1.0);
$CHECK = in_array('--check', $argv, true);

function out($m) { fwrite(STDOUT, '[' . gmdate('Y-m-d H:i:s') . "Z] $m\n"); }
if (!$NODE || !$TOKEN || !$URL) { out('set node, token, push_url in ' . CONF); exit(1); }

// ---- AMI credentials: own ini first, then the node's Allmon/Supermon ini ----------
function ami_creds(array $c, string $node): ?array {
    $a = $c['ami'] ?? [];
    if (!empty($a['user']) && !empty($a['secret'])) {
        return [$a['host'] ?? '127.0.0.1', (int)($a['port'] ?? 5038), $a['user'], $a['secret'], CONF];
    }
    $paths = ['/etc/allmon3/allmon3.ini', '/srv/http/supermon/allmon.ini', '/srv/http/allmon2/allmon.ini',
              '/var/www/html/supermon/allmon.ini', '/var/www/html/allmon2/allmon.ini', '/var/www/html/allmon.ini',
              '/etc/asterisk/allmon.ini'];
    foreach ($paths as $p) {
        if (!is_readable($p)) continue;
        $ini = @parse_ini_file($p, true, INI_SCANNER_RAW);
        $s = $ini[$node] ?? null;
        if (!$s) continue;
        $host = $s['host'] ?? '127.0.0.1';
        $port = 5038;
        if (strpos($host, ':') !== false) { [$host, $port] = explode(':', $host, 2); }
        $port = (int)($s['port'] ?? $port);
        $user = $s['user'] ?? $s['username'] ?? '';
        $pass = $s['passwd'] ?? $s['pass'] ?? $s['secret'] ?? '';
        if ($user && $pass) return [$host, $port, $user, $pass, $p];
    }
    return null;
}

// ---- tiny AMI client ----------------------------------------------------------------
class Ami {
    public $s; public $buf = ''; public $banner = '';
    function __construct($h, $p, $u, $pw) {
        $this->s = @fsockopen($h, $p, $en, $es, 5);
        if (!$this->s) throw new Exception("AMI connect $h:$p failed: $es");
        stream_set_timeout($this->s, 10);
        $this->banner = trim(fgets($this->s));
        $r = $this->req(['Action' => 'Login', 'Username' => $u, 'Secret' => $pw, 'Events' => 'off']);
        if (stripos($r['Response'] ?? '', 'success') === false) throw new Exception('AMI login refused');
    }
    function req(array $f): array {
        static $n = 0; $id = 'ttnc' . (++$n);
        $f['ActionID'] = $id;
        $txt = '';
        foreach ($f as $k => $v) $txt .= "$k: $v\r\n";
        fwrite($this->s, $txt . "\r\n");
        while (true) {
            $p = $this->packet();
            if ($p === null) throw new Exception('AMI closed');
            if (($p['ActionID'] ?? '') === $id) return $p;
        }
    }
    function packet(): ?array {
        while (strpos($this->buf, "\r\n\r\n") === false) {
            $d = fread($this->s, 65536);
            if ($d === false || ($d === '' && feof($this->s))) return null;
            if ($d === '') { $m = stream_get_meta_data($this->s); if ($m['timed_out']) return null; }
            $this->buf .= $d;
        }
        [$raw, $this->buf] = explode("\r\n\r\n", $this->buf, 2);
        $p = ['_lines' => []];
        foreach (explode("\r\n", $raw) as $l) {
            if (strpos($l, ':') === false) { $p['_lines'][] = ['Output', $l]; continue; }
            [$k, $v] = explode(':', $l, 2);
            $k = trim($k); $v = trim($v);
            $p['_lines'][] = [$k, $v];
            $p[$k] = isset($p[$k]) ? $p[$k] . "\n" . $v : $v;
        }
        return $p;
    }
}

function parse_alinks(string $v): array {      // "3,27233TK,65392TU" -> [node => K|U]
    $out = [];
    foreach (array_slice(explode(',', $v), 1) as $p) {
        if (preg_match('/^(.+?)[A-Z]([KU])$/', trim($p), $m)) $out[$m[1]] = $m[2];
    }
    return $out;
}

function xstat(Ami $a, string $node): array {
    $p = $a->req(['Action' => 'RptStatus', 'Command' => 'XStat', 'Node' => $node]);
    $vars = [];
    foreach ($p['_lines'] as [$k, $v]) {
        if ($k === 'Var' && strpos($v, '=') !== false) { [$vk, $vv] = explode('=', $v, 2); $vars[trim($vk)] = trim($vv); }
    }
    return [
        'rx' => ($vars['RPT_RXKEYED'] ?? '0') === '1',
        'links' => isset($vars['RPT_ALINKS']) ? parse_alinks($vars['RPT_ALINKS']) : null,
        'raw_ok' => stripos($p['Response'] ?? '', 'success') !== false,
    ];
}

function version_string(Ami $a): string {
    foreach (['core show version', 'show version'] as $cmd) {
        try {
            $p = $a->req(['Action' => 'Command', 'Command' => $cmd]);
            $txt = (string)($p['Output'] ?? '');            // PHP 7.0-safe (older HamVoIP php)
            foreach ($p['_lines'] as $ln) if ($ln[0] === 'Output') $txt .= "\n" . $ln[1];
            if (preg_match('/Asterisk[^\n]*/', $txt, $m)) return $m[0];
        } catch (Exception $e) { }
    }
    foreach (['/etc/hamvoip-version', '/etc/asl-release'] as $f) if (is_readable($f)) return trim(file_get_contents($f));
    return '';
}

// ---- push ---------------------------------------------------------------------------
function push(string $url, string $token, array $body): int {   // fix #5: returns the HTTP code (0 = no answer)
    $json = json_encode($body);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-TTN-Collector: $token"]]);
        $r = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'timeout' => 15, 'ignore_errors' => true,
            'header' => "Content-Type: application/json\r\nX-TTN-Collector: $token\r\n", 'content' => $json]]);
        $r = @file_get_contents($url, false, $ctx);
        $code = 0;
        foreach ($http_response_header ?? [] as $h) if (preg_match('#^HTTP/\S+ (\d+)#', $h, $m)) $code = (int)$m[1];
    }
    if ($code !== 200) out("push HTTP $code: " . substr((string)$r, 0, 200));
    return (int)$code;
}

// ---- main ---------------------------------------------------------------------------
$cr = ami_creds($c, $NODE);
if (!$cr) { out("no AMI login found for node $NODE -- add [ami] user/secret to " . CONF); exit(1); }
[$h, $p, $u, $pw, $src] = $cr;
try { $ami = new Ami($h, $p, $u, $pw); } catch (Exception $e) { out($e->getMessage() . " (creds from $src)"); exit(1); }
$ver = version_string($ami);
out("AMI $h:$p (creds from $src) banner '{$ami->banner}' version '$ver'");

if ($CHECK) {
    $x = xstat($ami, $NODE);
    out('XStat ' . ($x['raw_ok'] ? 'ok' : 'FAILED') . '; local RX keyed: ' . ($x['rx'] ? 'yes' : 'no')
        . '; direct links: ' . ($x['links'] === null ? 'RPT_ALINKS not reported' : (implode(', ', array_keys($x['links'])) ?: 'none')));
    $ok = push($URL, $TOKEN, ['version' => $ver, 'banner' => $ami->banner, 'sent_ts' => microtime(true), 'keys' => []]) === 200;
    out('heartbeat to ' . $URL . ': ' . ($ok ? 'accepted' : 'FAILED'));
    exit($ok ? 0 : 1);
}

@mkdir(dirname(QUEUE), 0755, true);
$queue = is_readable(QUEUE) ? (json_decode(file_get_contents(QUEUE), true) ?: []) : [];
$open = [];            // source => start_ts
$prevRx = null; $prevLinks = null;
$lastPush = 0; $lastBeat = 0;
// fix #5 (2026-12-14): after a failed push, wait before the next one --
// 5 s, 10, 20 ... up to 5 min. A 401/403 (token removed or replaced on the
// portal) pauses pushes for 1 hour; keys keep queuing (newest 5000 kept).
// Reinstalling from My Collectors restarts the service with a new token.
$nextPush = 0; $fails = 0;
out("collecting for node $NODE, push to $URL");
while (true) {
    try {
        $x = xstat($ami, $NODE);
    } catch (Exception $e) {
        out('AMI: ' . $e->getMessage() . ' -- exiting for systemd restart');
        file_put_contents(QUEUE, json_encode($queue));
        exit(1);
    }
    $now = microtime(true);
    $state = ['local' => $x['rx'] ? 'K' : 'U'] + ($x['links'] ?? []);
    if ($prevLinks !== null) {                           // first poll only seeds
        foreach ($state as $srcN => $st) {
            $was = $prevLinks[$srcN] ?? 'U';
            if ($st === 'K' && $was !== 'K') {
                $open[$srcN] = $now;
                $queue[] = ['source' => (string)$srcN, 'start_ts' => round($now, 2), 'end_ts' => null];
            } elseif ($st !== 'K' && $was === 'K' && isset($open[$srcN])) {
                $queue[] = ['source' => (string)$srcN, 'start_ts' => round($open[$srcN], 2), 'end_ts' => round($now, 2)];
                unset($open[$srcN]);
            }
        }
        foreach ($prevLinks as $srcN => $was) {          // link dropped while keyed
            if (!isset($state[$srcN]) && $was === 'K' && isset($open[$srcN])) {
                $queue[] = ['source' => (string)$srcN, 'start_ts' => round($open[$srcN], 2), 'end_ts' => round($now, 2)];
                unset($open[$srcN]);
            }
        }
    }
    $prevLinks = $state;

    if ($now >= $nextPush && (($queue && $now - $lastPush >= 5) || $now - $lastBeat >= 60)) {
        $batch = array_slice($queue, 0, 500);
        $code = push($URL, $TOKEN, ['version' => $ver, 'banner' => $ami->banner, 'sent_ts' => microtime(true), 'keys' => $batch]);
        if ($code === 200) {
            $queue = array_slice($queue, count($batch));
            $lastBeat = $now;
            if ($fails) out("push ok again after $fails failed tries");
            $fails = 0; $nextPush = 0;
        } elseif ($code === 401 || $code === 403) {
            $fails++;
            $nextPush = $now + 3600;
            out("portal refused this node's token (HTTP $code) -- pausing pushes 1 hour. Reinstall from My Collectors if this node should report.");
        } else {
            $fails++;
            $wait = min(300, 5 * (2 ** min($fails - 1, 6)));
            $nextPush = $now + $wait;
            out("push failed ($fails in a row) -- next try in {$wait} s");
        }
        $lastPush = $now;
        if (count($queue) > 5000) $queue = array_slice($queue, -5000);   // portal down for hours: keep newest
        file_put_contents(QUEUE, json_encode($queue));
    }
    usleep((int)($POLL * 1e6));
}
