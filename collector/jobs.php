<?php
/******************************************************************************
 * Unit setup jobs queued by Settings (openevse.db `jobs`). CLI only, as http.
 * Run every minute by the root task "OpenEVSE jobs and notifications"
 * (private/jobs_root.sh):
 *   php jobs.php --logins    make MQTT logins for queued "mqtt_on" jobs; if one is
 *                             new, touch secrets/reload.flag (the root script then
 *                             rebuilds Mosquitto's password file and reloads it)
 *   php jobs.php --run        carry out the queued jobs on the units
 * Kinds: emon (arg none|internal|external), mqtt_on, mqtt_off, restore (resolve settings, restore.php; arg = the
 * confirmed choices as JSON). For restore only what drift_lib.php found different is touched: "Update the unit" writes
 * the unit (setup wizard, hostname, time zone, Emoncms, MQTT); "Update our records" changes only MU Manager's own
 * records and never writes to the unit. Nothing secret is printed or logged.
 ******************************************************************************/
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('SESS_DIR', __DIR__);
define('OEV_SITE', dirname(__DIR__));
define('OEV_LB', OEV_SITE . '/loadbalancer');
chdir(OEV_SITE);
if (is_file(OEV_SITE . '/data/cfg_db_maint')) { @file_put_contents(SESS_DIR . '/jobs.log', date('Y-m-d H:i:s') . " INFO config DB maintenance; jobs skipped\n", FILE_APPEND | LOCK_EX); exit(0); }
if (is_file(OEV_SITE . '/private/sess_writers_pause')) { @file_put_contents(SESS_DIR . '/jobs.log', date('Y-m-d H:i:s') . " INFO writers paused; jobs skipped\n", FILE_APPEND | LOCK_EX); exit(0); }
require OEV_SITE . '/include_v5.php';
require OEV_SITE . '/sessions_lib.php';
require_once OEV_SITE . '/settings_lib.php';            // oev_site_url()
require_once OEV_LB . '/tools/users_lib.php';           // lb_users_load(), lb_users_save()
require_once OEV_SITE . '/drift_lib.php';               // restore: what differs (oev_drift_check / oev_drift_plan)
// The units' Emoncms server = this site's emoncms/ folder (Settings > Preferences > Site web address).
// v5 checks certificates (https); 2.8.2 gets it without a scheme and sends plain HTTP (its HTTPS pins a SHA1 fingerprint).
function emon_server($v5){ $u = oev_site_url(); if ($u === '') return ''; $u .= 'emoncms'; return $v5 ? $u : preg_replace('#^https?://#', '', $u); }

function jlog($m){ @file_put_contents(SESS_DIR . '/jobs.log', date('Y-m-d H:i:s') . ' ' . $m . "\n", FILE_APPEND | LOCK_EX); }
function jdb(){ static $d = null; if (!$d) $d = oev_cfg_db_open(array(PDO::ATTR_TIMEOUT => 10, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC)); return $d; }
function broker_port(){ return lb_broker_port(OEV_LB); }   // MQTT_PORT in .env, default 1883 (LAN / compose; not the unit-facing TLS port)
function broker_ip(){ return lb_broker_ip(OEV_LB); }
function finish($id, $ok, $msg){ jdb()->prepare("UPDATE jobs SET status = ?, msg = ?, done_at = ? WHERE id = ?")->execute(array($ok ? 'done' : 'failed', $msg, time(), $id)); jlog("job $id " . ($ok ? 'done' : 'FAILED') . ": $msg"); }

function is_v5($c){ return evse_config_is_v5($c); }   // version 4+, or max_current_soft (local/dev builds)

function job_emon($u, $mode){
	$id = (int)$u['id'];
	$r = evse_http($u, 'GET', 'config'); if (!$r['ok']) return array(false, "Could not read the unit's settings (HTTP {$r['code']}). It will need to be saved again.");
	$c = $r['json']; $v5 = is_v5($c);
	$sdb = sess_db();
	// node = the unit number. Only if another unit still holds that node: keep this unit's current node (or the lowest free one)
	$node = (string)$id;
	$held = $sdb->query("SELECT unit_id FROM emon_nodes WHERE node = " . $sdb->quote($node))->fetchColumn();
	if ($held !== false && (int)$held !== $id) {
		$node = $sdb->query("SELECT node FROM emon_nodes WHERE unit_id = $id")->fetchColumn();
		if ($node === false) { $used = $sdb->query("SELECT node FROM emon_nodes")->fetchAll(PDO::FETCH_COLUMN); $n = 1; while (in_array((string)$n, $used, true)) $n++; $node = (string)$n; }
	}
	if ($mode === 'internal') {
		if (emon_server($v5) === '') return array(false, 'The site web address is not known yet: set it in Settings > Preferences (or open Settings once in a browser), then save again.');
		$key = bin2hex(random_bytes(16));
		if ($v5) { $w = evse_http($u, 'POST', 'config', array('emoncms_enabled' => true, 'emoncms_server' => emon_server(true), 'emoncms_node' => $node, 'emoncms_apikey' => $key, 'emoncms_fingerprint' => '')); $ok = $w['ok'] && $w['code'] == 200; $code = $w['code']; unset($w); }
		else list($ok, $code) = evse_post_2x($u, 'saveemoncms', array('enable' => 'true', 'server' => emon_server(false), 'node' => $node, 'apikey' => $key, 'fingerprint' => ''));
		if ($ok) {   // the new node and key first, then drop the unit's old node (history is kept by unit, not by node)
			$sdb->prepare("INSERT OR REPLACE INTO emon_nodes (node, unit_id, key_hash, created_at) VALUES (?,?,?,?)")->execute(array($node, $id, hash('sha256', $key), time()));
			$sdb->prepare("DELETE FROM emon_nodes WHERE unit_id = ? AND node != ?")->execute(array($id, $node));
		}
		unset($key);
		return array($ok, $ok ? "Internal logging set up: the unit sends its readings to this server every 30 seconds (node $node)." : "The unit did not accept the Emoncms settings (HTTP $code).");
	}
	if ($mode === 'external') {
		$srv = trim((string)$u['emon_ext_server']); $en = trim((string)$u['emon_ext_node']); $ek = (string)$u['emon_ext_key'];
		if ($srv === '') return array(false, 'No external server was entered.');
		if ($v5) { $w = evse_http($u, 'POST', 'config', array('emoncms_enabled' => true, 'emoncms_server' => $srv, 'emoncms_node' => $en, 'emoncms_apikey' => $ek, 'emoncms_fingerprint' => '')); $ok = $w['ok'] && $w['code'] == 200; $code = $w['code']; unset($w); }
		else list($ok, $code) = evse_post_2x($u, 'saveemoncms', array('enable' => 'true', 'server' => preg_replace('#^https?://#', '', $srv), 'node' => $en, 'apikey' => $ek, 'fingerprint' => ''));
		if ($ok) $sdb->prepare("UPDATE emon_nodes SET key_hash = NULL WHERE unit_id = ?")->execute(array($id));
		return array($ok, $ok ? 'External Emoncms server set on the unit. This server now reads the unit directly every minute.' : "The unit did not accept the Emoncms settings (HTTP $code).");
	}
	// none
	if ($v5) { $w = evse_http($u, 'POST', 'config', array('emoncms_enabled' => false)); $ok = $w['ok'] && $w['code'] == 200; $code = $w['code']; unset($w); }
	else list($ok, $code) = evse_post_2x($u, 'saveemoncms', array('enable' => 'false', 'server' => (string)$c['emoncms_server'], 'node' => (string)$c['emoncms_node'], 'apikey' => '_DUMMY_PASSWORD', 'fingerprint' => (string)$c['emoncms_fingerprint']));
	if ($ok) $sdb->prepare("UPDATE emon_nodes SET key_hash = NULL WHERE unit_id = ?")->execute(array($id));
	return array($ok, $ok ? 'Emoncms output turned off on the unit. This server now reads the unit directly every minute.' : "The unit did not accept the change (HTTP $code).");
}

function job_mqtt($u, $on){
	$id = (int)$u['id']; $user = "u$id"; $topic = "openevse/u$id";
	$users = lb_users_load(OEV_LB);
	if ($on && empty($users[$user])) return array(false, 'No MQTT login yet (made on the next run).');
	$r = evse_http($u, 'GET', 'config'); if (!$r['ok']) return array(false, "Could not read the unit's settings (HTTP {$r['code']}).");
	$c = $r['json'];
	if (is_v5($c)) {
		if ($on) {
			$f = lb_v5_mqtt_on_fields(OEV_LB, $user, $topic, $users[$user]);
			if ($f === false) return array(false, 'Broker address not found in loadbalancer/.env.');
		} else {
			$f = array('mqtt_enabled' => false);
		}
		$w = evse_http($u, 'POST', 'config', $f); $ok = $w['ok'] && $w['code'] == 200; $code = $w['code']; unset($w, $f);
	} else {
		$broker = broker_ip(); if (!filter_var($broker, FILTER_VALIDATE_IP)) return array(false, 'Broker address not found in loadbalancer/.env.');
		$f = array('enable' => $on ? 'true' : 'false', 'server' => $on ? $broker : (string)($c['mqtt_server'] ?? $broker), 'port' => broker_port(), 'topic' => $on ? $topic : (string)($c['mqtt_topic'] ?? $topic),
			'user' => $on ? $user : (string)($c['mqtt_user'] ?? $user), 'pass' => $users[$user] ?? '', 'solar' => (string)($c['mqtt_solar'] ?? ''), 'grid_ie' => (string)($c['mqtt_grid_ie'] ?? ''));
		list($ok, $code) = evse_post_2x($u, 'savemqtt', $f); unset($f);
	}
	unset($users);
	if (!$ok) return array(false, "The unit did not accept the MQTT settings (HTTP $code).");
	return array(true, $on ? "MQTT turned on: the unit reports to the load balancer as $user." : 'MQTT turned off on the unit.');
}

// Resolve settings (restore.php): read the unit again now and act only on what still differs AND was listed in $arg
// (JSON {"unit":[item keys],"records":[item keys]} from the confirmed choices; empty = put everything back on the unit,
// the original Restore). The unit's CURRENT value is used for every record, never a value from the web request.
//  "Update the unit": plain fields (setup wizard, hostname, time zone) in one POST; Emoncms through job_emon (a new key: the unit
//    shows only a placeholder for the old one, so it can't be re-sent or checked); MQTT through job_mqtt (the saved login).
//  "Update our records": only MU Manager's own records change (evses.hostname, emon_mode / emon_ext_server / emon_ext_node,
//    emon_nodes.node, the learned MQTT flag in collector/drift_state.json). Nothing is sent to the unit for these.
function job_restore($u, $arg = ''){
	$r = evse_http($u, 'GET', 'config'); if (!$r['ok'] || !is_array($r['json'])) return array(false, "Could not read the unit's settings (HTTP {$r['code']}). Nothing was changed.");
	$c = $r['json']; if (!is_v5($c)) return array(false, 'Restore works on WiFi v4/v5 units only. Nothing was changed.');
	$id = (int)$u['id'];
	$row = jdb()->prepare('SELECT id, name, loadgroupid, emon_mode, emon_ext_server, emon_ext_node FROM evses WHERE id = ?'); $row->execute(array($id)); $row = $row->fetch();
	if ($row) $u = array_merge($u, $row);
	$ctx = oev_drift_ctx(array($id => $u + array('id' => $id)), sess_db()->query('SELECT unit_id, node FROM emon_nodes WHERE key_hash IS NOT NULL')->fetchAll(PDO::FETCH_KEY_PAIR));
	$d = oev_drift_check($u, $c, $ctx);
	if (!$d['items']) return array(true, 'Nothing to change: the unit already matches MU Manager.');
	$a = json_decode((string)$arg, true); $choices = array(); $skipped = array();
	if (is_array($a)) {
		$listed = array();
		foreach ((array)($a['unit'] ?? array()) as $k) { $choices[(string)$k] = 'unit'; $listed[(string)$k] = 1; }
		foreach ((array)($a['records'] ?? array()) as $k) { $choices[(string)$k] = 'records'; $listed[(string)$k] = 1; }
		$keep = array(); foreach ($d['items'] as $it) { if (isset($listed[$it['key']])) $keep[] = $it; else $skipped[] = $it['label']; }   // new since the page was shown: not touched
		$d['items'] = $keep;
		if (!$d['items']) return array(false, 'The differences changed since the page was shown, so nothing was done. Open it again. Now differs: ' . implode(', ', array_unique($skipped)) . '.');
	}
	$res = oev_drift_resolve($d, $choices);
	$done = array(); $bad = array(); $rec = array();
	// ---- Update our records ----
	foreach ($res['records'] as $it) {
		try {
			$k = $it['key'];
			if ($k === 'hostname') {
				$h = (string)($c['hostname'] ?? ''); if (!oev_drift_host_ok($h)) { $bad[] = 'hostname: the unit\'s hostname is not valid'; continue; }
				oev_drift_set_host($id, $h); $rec[] = 'hostname ' . $h;
			} elseif ($k === 'emon' && $it['fix'] === 'emon') {   // unit has Emoncms off: record it as off (what Settings > Units "Off" does)
				$w = oev_drift_cfg_rw(); $w->prepare("UPDATE evses SET emon_mode = 'none' WHERE id = ?")->execute(array($id)); $w = null;
				sess_db()->prepare('UPDATE emon_nodes SET key_hash = NULL WHERE unit_id = ?')->execute(array($id)); $rec[] = 'Emoncms off';
			} elseif ($k === 'emon_server') {   // external mode only
				$v = trim((string)($c['emoncms_server'] ?? '')); if ($v === '') { $bad[] = 'Emoncms server: blank on the unit'; continue; }
				$w = oev_drift_cfg_rw(); $w->prepare('UPDATE evses SET emon_ext_server = ? WHERE id = ?')->execute(array($v, $id)); $w = null; $rec[] = 'Emoncms server';
			} elseif ($k === 'emon_node') {
				$n = trim((string)($c['emoncms_node'] ?? '')); if (!preg_match('/^[A-Za-z0-9_.-]{1,32}$/', $n)) { $bad[] = 'Emoncms node: not a valid node name'; continue; }
				if (($u['emon_mode'] ?: 'internal') === 'internal') {
					$sdb = sess_db(); $held = $sdb->prepare('SELECT unit_id FROM emon_nodes WHERE node = ?'); $held->execute(array($n)); $held = $held->fetchColumn();
					if ($held !== false && (int)$held !== $id) { $bad[] = "Emoncms node $n: unit $held already has it"; continue; }
					$sdb->prepare('UPDATE emon_nodes SET node = ? WHERE unit_id = ?')->execute(array($n, $id));
				} else { $w = oev_drift_cfg_rw(); $w->prepare('UPDATE evses SET emon_ext_node = ? WHERE id = ?')->execute(array($n, $id)); $w = null; }
				$rec[] = "Emoncms node $n";
			} elseif ($k === 'mqtt') {   // not in a load group: stop expecting MQTT
				$st = oev_drift_state_load(); if (isset($st['units'][$id]['base'])) { $st['units'][$id]['base']['mqtt'] = 0; oev_drift_state_save($st); } $rec[] = 'MQTT not expected';
			} else $bad[] = $it['label'] . ': not kept as a record';
		} catch (Throwable $e) { $bad[] = $it['label'] . ': ' . $e->getMessage(); }
	}
	// ---- Update the unit ----
	$p = oev_drift_plan($u, array('items' => $res['unit']));
	if ($p['post']) {
		$w = evse_http($u, 'POST', 'config', $p['post'], false); $ok = $w['code'] >= 200 && $w['code'] < 300; unset($w);
		$nm = array('wizard_passed' => 'setup wizard', 'hostname' => 'hostname', 'time_zone' => 'time zone');
		$what = implode(', ', array_map(function($k) use ($nm){ return $nm[$k] ?? $k; }, array_keys($p['post'])));
		if ($ok) $done[] = $what . (isset($p['post']['hostname']) ? ' (the hostname takes effect at the next WiFi restart)' : ''); else $bad[] = "$what not accepted";
	}
	if ($p['emon'] !== null) { list($ok, $m) = job_emon($u, $p['emon']); if ($ok) $done[] = 'Emoncms (new key)'; else $bad[] = 'Emoncms: ' . $m; }
	if ($p['mqtt']) { list($ok, $m) = job_mqtt($u, true); if ($ok) $done[] = 'MQTT'; else $bad[] = 'MQTT: ' . $m; }
	if ($p['manual']) $bad[] = 'set by hand on the unit: ' . implode(', ', $p['manual']);
	return array(!$bad, ($done ? 'Updated the unit: ' . implode('; ', $done) . '. ' : '') . ($rec ? 'Updated our records: ' . implode('; ', $rec) . '. ' : '') . (!$done && !$rec ? 'Nothing was changed. ' : '') . ($bad ? 'Not done: ' . implode('; ', $bad) . '.' : ''));
}

$db = jdb();
$mode = $argv[1] ?? '--run';
$q = $db->query("SELECT * FROM jobs WHERE status = 'queued' ORDER BY id")->fetchAll();
if (!$q) exit(0);
if ($mode === '--logins') {
	$users = lb_users_load(OEV_LB); $new = 0;
	foreach ($q as $j) if ($j['kind'] === 'mqtt_on') { $k = 'u' . (int)$j['unit_id']; if (empty($users[$k])) { $users[$k] = bin2hex(random_bytes(12)); $new++; } }
	if ($new) { lb_users_save(OEV_LB, $users); touch(OEV_LB . '/secrets/reload.flag'); jlog("$new new MQTT login(s) made; broker reload requested"); }
	exit(0);
}
foreach ($q as $j) {
	$db->prepare("UPDATE jobs SET status = 'running' WHERE id = ? AND status = 'queued'")->execute(array($j['id']));
	try {
		$us = evse_units(array((int)$j['unit_id']));
		if (!isset($us[(int)$j['unit_id']])) { finish($j['id'], false, 'Unit not found.'); continue; }
		$u = $us[(int)$j['unit_id']];
		if ($j['kind'] === 'emon') list($ok, $msg) = job_emon($u, (string)$j['arg']);
		elseif ($j['kind'] === 'mqtt_on') list($ok, $msg) = job_mqtt($u, true);
		elseif ($j['kind'] === 'mqtt_off') list($ok, $msg) = job_mqtt($u, false);
		elseif ($j['kind'] === 'restore') list($ok, $msg) = job_restore($u, (string)$j['arg']);
		else { $ok = false; $msg = 'Unknown job.'; }
		if (function_exists('evse_home_slow_clear')) evse_home_slow_clear($u);
		finish($j['id'], $ok, $msg);
	} catch (Throwable $e) { finish($j['id'], false, 'Error: ' . $e->getMessage()); }
}
